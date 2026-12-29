<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Service\AccrualPostingService;
use OCA\LibreFinance\Service\AttributedCustomerService;
use OCA\LibreFinance\Service\CategoryTree;
use OCA\LibreFinance\Service\CustomFieldService;
use OCA\LibreFinance\Service\KeysetOrder;
use OCA\LibreFinance\Service\ListExclusions;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

final class InvoiceService {
    /** Technical ceiling of lines per document against malformed or abusive payloads, not a business rule. */
    public const MAX_LINES = 1000;
    /** Server-side list orders: SQL key, cursor shape, numeric key. */
    private const ORDER_KEYS=[
        'number'=>["COALESCE(i.number, '')",'/^.{0,80}$/Dsu',false],
        'kind'=>['i.kind','/^(invoice|bill)$/D',false],
        // The workflow order, not the alphabetical order of the stored codes.
        'status'=>["CASE i.status WHEN 'draft' THEN 1 WHEN 'issued' THEN 2 WHEN 'partially_paid' THEN 3"
            ." WHEN 'paid' THEN 4 WHEN 'cancelled' THEN 5 ELSE 6 END",'/^[1-6]$/D',true],
        'contact'=>["LOWER(COALESCE(oc.name, ''))",'/^.{0,255}$/Dsu',false],
        'category'=>["LOWER(COALESCE(ocat.name, ''))",'/^.{0,255}$/Dsu',false],
        'issue'=>['i.issue_on','/^\d{4}-\d{2}-\d{2}$/D',false],
        'due'=>['i.due_on','/^\d{4}-\d{2}-\d{2}$/D',false],
        'total'=>['i.total_minor','/^-?\d{1,18}$/D',true],
        'paid'=>['i.paid_minor','/^-?\d{1,18}$/D',true],
    ];
    private const MODULE='librefinance_invoicing';
    /** Audited draft tombstone; excluded from the default worklist. */
    private const REMOVED='removed';
    /** Commercial cancellation of an issued unpaid document; never a fiscal cancellation. */
    private const CANCELLED='cancelled';
    /**
     * Imported history of a document deleted in the source system: never issued here, read-only, and
     * kept apart from live data (no obligation, allocation, journal, bank or report effect).
     */
    public const ARCHIVED='archived';
    /** Audited reason of a document imported as cancelled in its source system. */
    public const HISTORICAL_CANCELLATION_REASON='Cancelled in the source system before import';
    public const REASON_MAX_LENGTH=500;
    /** Upper bound of source payments proven or read for one document. */
    public const HISTORICAL_PAYMENT_MAX_ROWS=100;

    public function __construct(
        private FinanceApi $finance,
        private TaxService $taxes,
        private ObligationService $obligations,
        private IDBConnection $db,
        private IUserSession $session,
        private CustomFieldService $customFields,
        private OriginIdentityService $origins,
        private AccrualPostingService $accruals,
        private AttributedCustomerService $attribution,
    ) {}

    public function list(int $spaceId,int $afterId=0,string $kind='',string $status='',string $issueFrom='',string $issueThrough='',
        string $search='',int $contactId=0,int $categoryId=0,string $dueFrom='',string $dueThrough='',
        int $amountMin=0,int $amountMax=0,string $order='id',string $afterDue='',string $exclude='',string $afterKey='',
        array $customFieldFilters=[]):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if($afterId<0){throw new DomainException('invalid_cursor');}
        // "recent" is the older name of due_desc.
        $order=$order==='recent'?'due_desc':$order;
        $sortKey=null;
        $desc=false;
        if($order!=='id'){
            if(!preg_match('/^([a-z]+)_(asc|desc)$/D',$order,$match)||!isset(self::ORDER_KEYS[$match[1]])){
                throw new DomainException('invalid_invoice_filter');
            }
            [$sortKey,$desc]=[$match[1],$match[2]==='desc'];
        }
        $afterKey=$afterKey===''&&$sortKey==='due'?$afterDue:$afterKey;
        // A sorted list pages on (key, id): a later page needs both parts of the cursor.
        if($sortKey!==null && $afterId>0 && !preg_match(self::ORDER_KEYS[$sortKey][1],$afterKey)){
            throw new DomainException('invalid_cursor');
        }
        if($kind!=='' && !in_array($kind,['invoice','bill'],true)){
            throw new DomainException('invalid_invoice_kind');
        }
        if($status!=='' && !in_array($status,['draft','issued','partially_paid','paid','cancelled','attention',self::ARCHIVED],true)){
            throw new DomainException('invalid_invoice_status');
        }
        $validateDate = static function (string $date): void {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                throw new DomainException('invalid_invoice_period');
            }
            [$y, $m, $d] = explode('-', $date);
            if (!checkdate((int)$m, (int)$d, (int)$y)) {
                throw new DomainException('invalid_invoice_period');
            }
        };
        if ($issueFrom !== '') {
            $validateDate($issueFrom);
        }
        if ($issueThrough !== '') {
            $validateDate($issueThrough);
        }
        if ($issueFrom !== '' && $issueThrough !== '' && $issueFrom > $issueThrough) {
            throw new DomainException('invalid_invoice_period');
        }
        foreach ([$dueFrom, $dueThrough] as $date) {
            if ($date !== '') {
                $validateDate($date);
            }
        }
        if ($dueFrom !== '' && $dueThrough !== '' && $dueFrom > $dueThrough) {
            throw new DomainException('invalid_invoice_period');
        }
        $term = trim($search);
        if (mb_strlen($term) > 120 || $contactId < 0 || $categoryId < 0 || $amountMin < 0 || $amountMax < 0
            || ($amountMin > 0 && $amountMax > 0 && $amountMin > $amountMax)) {
            throw new DomainException('invalid_invoice_filter');
        }
        $excluded = ListExclusions::parse($exclude, ['contact', 'category', 'amount'], 'invalid_invoice_filter');
        $fieldFilters=$this->customFields->listFilters($spaceId,$customFieldFilters,
            $kind!==''?[$kind]:['invoice','bill'],'invalid_invoice_filter');
        $q=$this->db->getQueryBuilder();
        $fields=['id','number','kind','status','contact_id','currency',
            'issue_on','due_on','country','region','subtotal_minor','tax_minor','withheld_minor',
            'total_minor','paid_minor','version','category_id','attributed_contact_id'];
        $q->select(...array_map(static fn(string $field):string=>'i.'.$field,$fields))
            ->from('lfi_invoices','i')
            ->where($q->expr()->eq('i.space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)));
        // A name sorts by the contact's or category's name in the same workspace.
        if($sortKey==='contact'){
            $q->leftJoin('i','lf_contacts','oc',$q->expr()->andX(
                $q->expr()->eq('oc.id','i.contact_id'),$q->expr()->eq('oc.space_id','i.space_id')));
        }elseif($sortKey==='category'){
            $q->leftJoin('i','lf_categories','ocat',$q->expr()->andX(
                $q->expr()->eq('ocat.id','i.category_id'),$q->expr()->eq('ocat.space_id','i.space_id')));
        }
        if($sortKey!==null){
            // The cursor is the key as the database computes it (LOWER and collation differ between engines).
            $q->selectAlias($q->createFunction(self::ORDER_KEYS[$sortKey][0]),'sort_key');
        }
        if($sortKey===null){
            $q->andWhere($q->expr()->gt('i.id',$q->createNamedParameter($afterId,IQueryBuilder::PARAM_INT)));
        }elseif($afterId>0){
            $numeric=self::ORDER_KEYS[$sortKey][2];
            KeysetOrder::after($q,self::ORDER_KEYS[$sortKey][0],'i.id',$desc,$numeric?(int)$afterKey:$afterKey,$afterId);
        }
        // Removed draft tombstones are never part of the active worklist; archived source history is
        // listed only when explicitly requested (status=archived), never with live documents.
        $q->andWhere($q->expr()->neq('i.status',$q->createNamedParameter(self::REMOVED)));
        if($status!==self::ARCHIVED){
            $q->andWhere($q->expr()->neq('i.status',$q->createNamedParameter(self::ARCHIVED)));
        }
        // Filter before pagination, never after a page is loaded in Vue.
        if($kind!==''){
            $q->andWhere($q->expr()->eq('i.kind',$q->createNamedParameter($kind)));
        }
        if($issueFrom!==''){
            $q->andWhere($q->expr()->gte('i.issue_on',$q->createNamedParameter($issueFrom)));
        }
        if($issueThrough!==''){
            $q->andWhere($q->expr()->lte('i.issue_on',$q->createNamedParameter($issueThrough)));
        }
        if($dueFrom!==''){
            $q->andWhere($q->expr()->gte('i.due_on',$q->createNamedParameter($dueFrom)));
        }
        if($dueThrough!==''){
            $q->andWhere($q->expr()->lte('i.due_on',$q->createNamedParameter($dueThrough)));
        }
        // "Is not" keeps the documents without a contact or category too.
        if($contactId>0){
            $contact=$q->createNamedParameter($contactId,IQueryBuilder::PARAM_INT);
            $q->andWhere(in_array('contact',$excluded,true)
                ? $q->expr()->orX($q->expr()->isNull('i.contact_id'),$q->expr()->neq('i.contact_id',$contact))
                : $q->expr()->eq('i.contact_id',$contact));
        }
        if($categoryId>0){
            $categories=$q->createNamedParameter(
                CategoryTree::withDescendants($this->db,$spaceId,$categoryId),IQueryBuilder::PARAM_INT_ARRAY);
            $q->andWhere(in_array('category',$excluded,true)
                ? $q->expr()->orX($q->expr()->isNull('i.category_id'),$q->expr()->notIn('i.category_id',$categories))
                : $q->expr()->in('i.category_id',$categories));
        }
        foreach($fieldFilters as $filter){
            $q->andWhere($this->customFields->filterCondition($q,$spaceId,'i.id',$filter));
        }
        $range=ListExclusions::amountRange($q,'i.total_minor',$amountMin,$amountMax,in_array('amount',$excluded,true));
        if($range!==null){
            $q->andWhere($range);
        }
        if($term!==''){
            // Number or contact name; the contact must belong to the same workspace.
            $q->leftJoin('i','lf_contacts','sc',$q->expr()->andX(
                $q->expr()->eq('sc.id','i.contact_id'),
                $q->expr()->eq('sc.space_id','i.space_id'),
            ));
            $pattern='%'.$this->db->escapeLikeParameter($term).'%';
            $q->andWhere($q->expr()->orX(
                $q->expr()->iLike('i.number',$q->createNamedParameter($pattern)),
                $q->expr()->iLike('sc.name',$q->createNamedParameter($pattern)),
            ));
        }
        // Issued documents without a verified obligation link must remain
        // actionable. A scoped LEFT JOIN uses the per-space unique index
        // and avoids a DBAL-escaped NOT IN subquery (invalid on PostgreSQL).
        if($status==='attention'){
            $q->leftJoin('i','lf_invoice_obligation_links','l',
                $q->expr()->andX(
                    $q->expr()->eq('l.invoice_id','i.id'),
                    $q->expr()->eq('l.space_id','i.space_id'),
                ));
            $q->andWhere($q->expr()->orX(
                $q->expr()->eq('i.status',$q->createNamedParameter('draft')),
                $q->expr()->isNull('l.invoice_id'),
            ));
        }elseif($status!==''){
            $q->andWhere($q->expr()->eq('i.status',$q->createNamedParameter($status)));
        }
        if($sortKey!==null){
            KeysetOrder::order($q,self::ORDER_KEYS[$sortKey][0],'i.id',$desc);
        }else{
            $q->orderBy('i.id','ASC');
        }
        $rows=$q->setMaxResults(51)->executeQuery()->fetchAllAssociative();
        $more=count($rows)>50;
        $rows=array_slice($rows,0,50);
        foreach($rows as &$row){$row=self::cast($row);}
        unset($row);
        // Two batched reads, not a per-invoice query; respect each sales/bills
        // field definition and the authenticated finance-space permissions.
        foreach(['invoice','bill'] as $type){
            $ids=array_column(array_filter($rows,static fn(array $row):bool=>$row['kind']===$type),'id');
            $values=$this->customFields->valuesForEntities($spaceId,$type,$ids);
            foreach($rows as &$row){
                if($row['kind']===$type){
                    $row['custom_fields']=$values[$row['id']]??[];
                }
            }
            unset($row);
        }
        // One batched read; documents without a verified identity stay "unknown".
        $origins=$this->origins->originFor($spaceId,array_map(static fn(array $row):int=>(int)$row['id'],$rows));
        foreach($rows as &$row){$row['origin']=$origins[(int)$row['id']];}
        unset($row);
        $last=$rows===[]?null:end($rows);
        $nextKey=$more&&$sortKey!==null?(string)($last['sort_key']??''):null;
        foreach($rows as &$row){unset($row['sort_key']);}
        unset($row);
        return ['invoices'=>$rows,'nextAfterId'=>$more?(int)$last['id']:null,
            'nextAfterDue'=>$more&&$sortKey==='due'?(string)$last['due_on']:null,
            'nextAfterKey'=>$nextKey];
    }

    /**
     * Read-only advisory lookup. A document reference is not an origin identity.
     * The existing document, if supplied, owns its evidence; never trust a
     * caller to substitute its party or exclude an arbitrary candidate.
     *
     * @return array<string,mixed>
     */
    public function duplicateCandidates(int $spaceId, int $invoiceId = 0, string $kind = '',
        int $contactId = 0, string $reference = '', string $issueOn = '',
        string $totalMinor = '', int $afterId = 0, string $sourceNamespace = '',
        string $sourceCompany = '', string $resource = '', string $sourceRecordId = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if ($invoiceId < 0 || $contactId < 0 || $afterId < 0) {
            throw new DomainException('invalid_duplicate_evidence');
        }
        $keyParts = [trim($sourceNamespace), trim($sourceCompany), trim($resource), trim($sourceRecordId)];
        $suppliedParts = count(array_filter($keyParts, static fn(string $p): bool => $p !== ''));
        // The origin key is all-or-nothing and only valid for new-document evidence.
        if ($suppliedParts !== 0 && ($suppliedParts !== 4 || $invoiceId > 0)) {
            throw new DomainException('invalid_duplicate_evidence');
        }
        $knownDocumentId = null;
        $knownOrigin = null;
        if ($invoiceId > 0) {
            if ($kind !== '' || $contactId !== 0 || $reference !== '' || $issueOn !== '' || $totalMinor !== '') {
                throw new DomainException('invalid_duplicate_evidence');
            }
            $document = $this->find($spaceId, $invoiceId);
            if ($document === null) {
                throw new DomainException('invoice_not_found');
            }
            $knownDocumentId = (int)$document['id'];
            $kind = (string)$document['kind'];
            $contactId = (int)$document['contact_id'];
            $reference = (string)$document['number'];
            $issueOn = (string)$document['issue_on'];
            $totalMinor = (string)$document['total_minor'];
            $currency = (string)$document['currency'];
            $knownOrigin = $this->origins->originFor($spaceId, [$knownDocumentId])[$knownDocumentId];
        } else {
            $currency = $this->finance->currency($spaceId, self::MODULE);
            if ($contactId > 0) {
                $this->finance->requireActiveContact($spaceId, self::MODULE, $contactId);
            }
        }

        // Exact origin identity: complete workspace-scoped key only; a number
        // or reference is never an origin. A miss is "not_found", never an error.
        $originStatus = $knownOrigin !== null
            ? ($knownOrigin['status'] === 'verified' ? 'verified' : 'unknown')
            : 'not_supplied';
        $originMatch = null;
        if ($suppliedParts === 4) {
            try {
                $hit = $this->origins->lookup($spaceId, $sourceNamespace, $sourceCompany, $resource, $sourceRecordId);
                $originMatch = ['invoiceId' => (int)$hit['invoiceId'], 'identity' => $hit['identity']];
                $originStatus = 'verified_exact';
            } catch (DomainException $e) {
                if ($e->getMessage() !== 'origin_identity_not_found') {
                    throw $e;
                }
                $originStatus = 'not_found';
            }
        }

        $reference = strtoupper(trim($reference, ' '));
        if ($kind !== '' && !in_array($kind, ['invoice', 'bill'], true)) {
            throw new DomainException('invalid_invoice_kind');
        }
        if ($reference !== '' && !preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $reference)) {
            throw new DomainException('invalid_duplicate_evidence');
        }
        $from = $through = null;
        if ($issueOn !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $issueOn)) {
                throw new DomainException('invalid_date');
            }
            [$year, $month, $day] = array_map('intval', explode('-', $issueOn));
            if (!checkdate($month, $day, $year)) {
                throw new DomainException('invalid_date');
            }
            $date = new \DateTimeImmutable($issueOn, new \DateTimeZone('UTC'));
            $from = max(new \DateTimeImmutable('0001-01-01', new \DateTimeZone('UTC')), $date->modify('-3 days'))->format('Y-m-d');
            $through = min(new \DateTimeImmutable('9999-12-31', new \DateTimeZone('UTC')), $date->modify('+3 days'))->format('Y-m-d');
        }
        $amount = null;
        if ($totalMinor !== '') {
            if (!preg_match('/^[1-9][0-9]{0,12}$/D', $totalMinor) || (int)$totalMinor > TaxCalculator::MAX_MINOR) {
                throw new DomainException('invalid_duplicate_evidence');
            }
            $amount = (int)$totalMinor;
        }
        $dateAndAmount = $from !== null && $amount !== null;
        $complete = $kind !== '' && $contactId > 0 && ($reference !== '' || $dateAndAmount);
        $result = [
            'contractVersion' => 1,
            'knownDocumentId' => $knownDocumentId,
            // verified_exact|not_found|not_supplied (new evidence); verified|unknown (known document).
            'originIdentityStatus' => $originStatus,
            'originMatch' => $originMatch,
            'knownDocumentOrigin' => $knownOrigin,
            'evidence' => [
                'kind' => $kind, 'contactId' => $contactId ?: null, 'currency' => $currency,
                'reference' => $reference ?: null, 'issueOn' => $issueOn ?: null,
                'totalMinor' => $amount, 'dateToleranceDays' => 3,
            ],
            'status' => $complete ? 'no_candidate' : 'incomplete_evidence',
            'candidates' => [],
            'nextAfterId' => null,
        ];
        if (!$complete) {
            // An exact origin match is a complete result of its own: never hide it.
            if ($originMatch !== null) {
                $result['status'] = 'no_candidate';
            }
            return $result;
        }

        $q = $this->db->getQueryBuilder();
        $matches = [];
        if ($reference !== '') {
            $matches[] = $q->expr()->eq('number', $q->createNamedParameter($reference));
        }
        if ($dateAndAmount) {
            $matches[] = $q->expr()->andX(
                $q->expr()->eq('total_minor', $q->createNamedParameter($amount, IQueryBuilder::PARAM_INT)),
                $q->expr()->gte('issue_on', $q->createNamedParameter($from)),
                $q->expr()->lte('issue_on', $q->createNamedParameter($through)),
            );
        }
        $q->select('id', 'number', 'kind', 'contact_id', 'currency', 'status', 'issue_on', 'total_minor')
            ->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))
            ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('currency', $q->createNamedParameter($currency)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            // Removed draft tombstones and archived source history are not duplicate candidates.
            ->andWhere($q->expr()->notIn('status', $q->createNamedParameter([self::REMOVED, self::ARCHIVED],
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere(count($matches) === 1 ? $matches[0] : $q->expr()->orX(...$matches));
        if ($knownDocumentId !== null) {
            $q->andWhere($q->expr()->neq('id', $q->createNamedParameter($knownDocumentId, IQueryBuilder::PARAM_INT)));
        }
        if ($originMatch !== null) {
            // The verified exact match is reported in originMatch, not as a possible duplicate.
            $q->andWhere($q->expr()->neq('id', $q->createNamedParameter($originMatch['invoiceId'], IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->orderBy('id', 'ASC')->setMaxResults(51)->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        $rowOrigins = $this->origins->originFor($spaceId, array_map(static fn(array $r): int => (int)$r['id'], $rows));
        foreach ($rows as $row) {
            $reasons = [];
            if ($reference !== '' && $row['number'] === $reference) {
                $reasons[] = 'same_reference';
            }
            if ($dateAndAmount && (int)$row['total_minor'] === $amount
                && $row['issue_on'] >= $from && $row['issue_on'] <= $through) {
                $reasons[] = 'same_total';
                $reasons[] = $row['issue_on'] === $issueOn ? 'same_issue_date' : 'near_issue_date';
            }
            $result['candidates'][] = [
                'id' => (int)$row['id'],
                'reference' => (string)$row['number'],
                'kind' => (string)$row['kind'],
                'contactId' => (int)$row['contact_id'],
                'currency' => (string)$row['currency'],
                'status' => (string)$row['status'],
                'issueOn' => (string)$row['issue_on'],
                'totalMinor' => (int)$row['total_minor'],
                'matchReasons' => $reasons,
                'classification' => 'possible_duplicate',
                'origin' => $rowOrigins[(int)$row['id']],
            ];
        }
        $result['status'] = $rows === [] ? 'no_candidate' : 'candidates';
        $result['nextAfterId'] = $more ? (int)end($rows)['id'] : null;
        return $result;
    }

    public function show(int $spaceId,int $invoiceId):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        // The header, lines and custom fields are separate reads. Re-read the
        // header afterwards and retry, so a correction committed in between
        // can never produce a payload mixing two revisions.
        for($attempt=0;$attempt<3;$attempt++){
            $invoice=$this->find($spaceId,$invoiceId);
            if(!$invoice){throw new DomainException('invoice_not_found');}
            $payload=$this->assembleDetail($spaceId,$invoiceId,$invoice);
            $after=$this->find($spaceId,$invoiceId);
            if($after&&(int)$after['version']===(int)$invoice['version']
                &&$after['status']===$invoice['status']){return $payload;}
        }
        throw new DomainException('invoice_concurrent_change');
    }

    /**
     * Validates the attributed customers of lines that will create documents later (a recurring
     * template), exactly as a new draft does: active contacts of the workspace, never the document's own.
     *
     * @param array<array-key,mixed> $lines
     */
    public function requireLineAttributions(int $spaceId,int $contactId,array $lines):void {
        $this->attribution->requireDocumentAttribution($spaceId,null,AttributedCustomerService::lineIds($lines),$contactId);
    }

    /**
     * Inserts the calculated lines of a document, in order.
     *
     * @param list<array<string,mixed>> $details
     * @return list<int> the new line ids, in line order
     */
    private function insertLines(int $spaceId,int $invoiceId,array $details):array {
        $ids=[];
        foreach($details as $line){
            $this->insert('lfi_invoice_lines',['space_id'=>$spaceId,'invoice_id'=>$invoiceId]+$line);
            $ids[]=(int)$this->db->lastInsertId('*PREFIX*lfi_invoice_lines');
        }
        return $ids;
    }

    /**
     * @param list<int> $oldLineIds
     * @param list<int> $lineIds new line ids in line order
     * @param array<int,array<int,string>> $byIndex values (JSON) by line index
     */
    private function saveLineValues(int $spaceId,string $kind,array $oldLineIds,array $lineIds,array $byIndex):void {
        $values=[];
        foreach($byIndex as $index=>$byField){
            if(isset($lineIds[$index])){$values[$lineIds[$index]]=$byField;}
        }
        if($oldLineIds!==[]||$values!==[]){
            $this->customFields->replaceLineValues($spaceId,$kind,$oldLineIds,$values);
        }
    }

    /** @return list<int> the stored line ids of a document, in line order */
    private function storedLineIds(int $spaceId,int $invoiceId):array {
        $q=$this->db->getQueryBuilder();
        $q->select('id')->from('lfi_invoice_lines')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->orderBy('line_no','ASC');
        return array_map('intval',$q->executeQuery()->fetchFirstColumn());
    }

    /** @return list<?int> the attributed customer of each stored line of a document, in line order */
    private function storedLineAttributions(int $spaceId,int $invoiceId):array {
        $q=$this->db->getQueryBuilder();
        $q->select('attributed_contact_id')->from('lfi_invoice_lines')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->orderBy('line_no','ASC');
        return array_map(static fn(array $r):?int=>$r['attributed_contact_id']!==null?(int)$r['attributed_contact_id']:null,
            $q->executeQuery()->fetchAllAssociative());
    }

    /** @param array<string,mixed> $invoice @return array<string,mixed> */
    private function assembleDetail(int $spaceId,int $invoiceId,array $invoice):array {
        $q=$this->db->getQueryBuilder();
        $q->select('id','line_no','description','quantity','unit_price_minor',
            'tax_rule_id','tax_snapshot','base_minor','tax_minor','withheld_minor','total_minor','attributed_contact_id')
            ->from('lfi_invoice_lines')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->orderBy('line_no','ASC');
        $lines=$q->executeQuery()->fetchAllAssociative();
        foreach($lines as &$line){
            foreach(['id','line_no','quantity','unit_price_minor','base_minor',
                'tax_minor','withheld_minor','total_minor'] as $field){$line[$field]=(int)$line[$field];}
            $line['tax_rule_id']=$line['tax_rule_id']!==null?(int)$line['tax_rule_id']:null;
            // Null inherits the document's attributed customer.
            $line['attributed_contact_id']=$line['attributed_contact_id']!==null?(int)$line['attributed_contact_id']:null;
            $line['tax_snapshot']=$line['tax_snapshot']!==null
                ?json_decode($line['tax_snapshot'],true,flags:JSON_THROW_ON_ERROR):null;
        }
        unset($line);
        // Values of the item fields (module fields of invoice_line or bill_line), one batched read.
        $lineValues=$this->customFields->valuesForEntities($spaceId,(string)$invoice['kind'].'_line',
            array_column($lines,'id'));
        foreach($lines as &$line){$line['custom_fields']=$lineValues[$line['id']]??[];}
        unset($line);
        $q=$this->db->getQueryBuilder();
        $q->select('al.id','al.bank_account_id','al.journal_id','al.amount_minor','al.created_at')
            ->selectAlias('j.effective_on','paid_on')
            ->from('lfi_allocations','al')
            ->leftJoin('al','lf_journals','j',$q->expr()->andX(
                $q->expr()->eq('j.id','al.journal_id'),$q->expr()->eq('j.space_id','al.space_id')))
            ->where($q->expr()->eq('al.space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('al.invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->orderBy('al.id','ASC');
        $allocations=$q->executeQuery()->fetchAllAssociative();
        foreach($allocations as &$a){
            foreach(['id','bank_account_id','journal_id','amount_minor','created_at'] as $f){$a[$f]=(int)$a[$f];}
            $a['paid_on']=$a['paid_on']===null?null:(string)$a['paid_on'];
        }
        unset($a);
        // Reversed payments (estornos): history only, never part of paid_minor.
        $q=$this->db->getQueryBuilder();
        $q->select('id','allocation_id','bank_account_id','journal_id','reversal_journal_id','amount_minor',
            'reason','created_by','created_at')
            ->from('lfi_allocation_reversals')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->orderBy('id','ASC');
        $reversals=[];
        foreach($q->executeQuery()->fetchAllAssociative() as $r){
            $reversals[]=['id'=>(int)$r['id'],'allocation_id'=>(int)$r['allocation_id'],
                'bank_account_id'=>(int)$r['bank_account_id'],'journal_id'=>(int)$r['journal_id'],
                'reversal_journal_id'=>(int)$r['reversal_journal_id'],'amount_minor'=>(int)$r['amount_minor'],
                'reason'=>(string)$r['reason'],'created_by'=>(string)$r['created_by'],'created_at'=>(int)$r['created_at']];
        }
        $cast=self::cast($invoice);
        $cast['custom_fields']=$this->customFields->valuesForEntities($spaceId,
            $cast['kind'],[$invoiceId])[$invoiceId]??[];
        $cast['origin']=$this->origins->originFor($spaceId,[$invoiceId])[$invoiceId];
        // Historical evidence is reported apart from recorded settlements; the
        // remaining payable balance is total - evidence - allocations.
        $historical=$this->historicalPaid($spaceId,$invoiceId);
        $cast['historical_paid_minor']=$historical;
        $cast['remaining_minor']=in_array($cast['status'],[self::CANCELLED,self::ARCHIVED],true)?0
            :max(0,(int)$cast['total_minor']-$historical-(int)$cast['paid_minor']);
        return ['invoice'=>$cast,'lines'=>$lines,'allocations'=>$allocations,'paymentReversals'=>$reversals,
            'obligationId'=>$this->obligations->linkedObligationId($spaceId,$invoiceId),
            'cancellation'=>$cast['status']===self::CANCELLED?$this->cancellationEvidence($spaceId,$invoiceId):null,
            'accrual'=>$this->accruals->stateOf($spaceId,$invoiceId),
            'sourceEvidence'=>$this->sourceEvidence($spaceId,$invoiceId),
            'historicalPayments'=>$this->historicalPaymentDetail($spaceId,$invoiceId,
                (string)$cast['kind'],(string)$cast['currency'],$historical)];
    }

    /**
     * Pure proof of the source-payment history of ONE imported document. It is
     * accepted only when complete (exact sum equals the immutable
     * source_paid_minor), each transaction is unique in the group, directions
     * match the kind (bill = out, invoice = in) and currency/scale are uniform.
     * It never implies a settlement, allocation or journal.
     *
     * @param list<array<string,mixed>> $rows sourceId, bookingDate, direction, amountMinor, currency, scale, accountId
     * @return list<array{sourceId:string,bookingDate:string,direction:string,amountMinor:int,currency:string,scale:int,accountId:int}>
     */
    public static function proveHistoricalPayments(string $kind,int $sourcePaidMinor,string $currency,array $rows):array {
        if(!in_array($kind,['bill','invoice'],true)||$sourcePaidMinor<0||!preg_match('/^[A-Z]{3}$/D',$currency)){
            throw new DomainException('historical_payment_invalid');
        }
        if($rows===[]){
            if($sourcePaidMinor!==0){throw new DomainException('historical_payment_incomplete');}
            return [];
        }
        if($sourcePaidMinor===0||!array_is_list($rows)||count($rows)>self::HISTORICAL_PAYMENT_MAX_ROWS){
            throw new DomainException('historical_payment_invalid');
        }
        $direction=$kind==='bill'?'out':'in';
        $seen=[];$out=[];$sum=0;$scale=null;
        foreach($rows as $row){
            if(!is_array($row)){throw new DomainException('historical_payment_invalid');}
            $id=$row['sourceId']??null;
            if(!is_string($id)||preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D',$id)!==1){
                throw new DomainException('historical_payment_invalid');
            }
            if(isset($seen[$id])){throw new DomainException('historical_payment_multiply_claimed');}
            $seen[$id]=true;
            $date=$row['bookingDate']??null;
            $parsed=is_string($date)?\DateTimeImmutable::createFromFormat('!Y-m-d',$date):false;
            if(!$parsed||$parsed->format('Y-m-d')!==$date){throw new DomainException('historical_payment_invalid');}
            $dir=$row['direction']??null;
            if($dir!=='in'&&$dir!=='out'){throw new DomainException('historical_payment_invalid');}
            if($dir!==$direction){throw new DomainException('historical_payment_direction_mismatch');}
            $amount=$row['amountMinor']??null;
            if(!is_int($amount)||$amount<=0||$amount>9000000000000){
                throw new DomainException('historical_payment_invalid');
            }
            if(($row['currency']??null)!==$currency){throw new DomainException('historical_payment_currency_mismatch');}
            $rowScale=$row['scale']??null;
            if(!is_int($rowScale)||$rowScale<0||$rowScale>8||($scale!==null&&$scale!==$rowScale)){
                throw new DomainException('historical_payment_invalid');
            }
            $scale=$rowScale;
            $account=$row['accountId']??null;
            if(!is_int($account)||$account<1){throw new DomainException('historical_payment_invalid');}
            // Every amount is capped, so the running sum cannot overflow before this check.
            $sum+=$amount;
            if($sum>$sourcePaidMinor){throw new DomainException('historical_payment_sum_mismatch');}
            $out[]=['sourceId'=>$id,'bookingDate'=>$date,'direction'=>$direction,'amountMinor'=>$amount,
                'currency'=>$currency,'scale'=>$rowScale,'accountId'=>$account];
        }
        if($sum!==$sourcePaidMinor){throw new DomainException('historical_payment_sum_mismatch');}
        usort($out,static fn(array $a,array $b):int=>strcmp($a['bookingDate']."\0".$a['sourceId'],
            $b['bookingDate']."\0".$b['sourceId']));
        return $out;
    }

    /**
     * Persist the proven source-payment history of an imported document. Source
     * history only: no allocation, settlement, journal, obligation or balance
     * is written, and paid_minor/outstanding never change. A second identical
     * call replays; a different group, or a source transaction already claimed
     * by another document of the space, is refused.
     *
     * The claim is scoped by the verified source namespace (system, company,
     * instance) and the source transaction ID; equal IDs of different
     * namespaces never collide.
     *
     * @param list<array<string,mixed>> $rows
     * @param array{system:string,companyId:string,instanceId:string} $source
     * @return array{recorded:int,replayed:bool,totalMinor:int}
     */
    public function recordHistoricalPayments(int $spaceId,int $invoiceId,array $rows,array $source):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        foreach(['system','companyId','instanceId'] as $part){
            if(!is_string($source[$part]??null)||$source[$part]===''||strlen($source[$part])>128){
                throw new DomainException('historical_payment_namespace_invalid');
            }
        }
        $uid=$this->uid();
        $this->db->beginTransaction();
        try{
            // Serialize history recording per destination document before any read: a
            // same-value UPDATE takes the row lock on every supported engine (SQLite becomes
            // the writer), so two concurrent groups cannot both see an empty history. The
            // loser then replays an identical group or conflicts on a different one.
            $lock=$this->db->getQueryBuilder();
            $lock->update('lfi_invoices')->set('space_id',$lock->createFunction('space_id'))
                ->where($lock->expr()->eq('space_id',$lock->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($lock->expr()->eq('id',$lock->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
            $lock->executeStatement();
            $inv=$this->find($spaceId,$invoiceId);
            $paid=$inv?$this->originPaid($spaceId,$invoiceId):null;
            // Only a document with an immutable imported origin can carry source history.
            if(!$inv||$paid===null||!in_array((string)$inv['kind'],['bill','invoice'],true)){
                throw new DomainException('historical_payment_origin_missing');
            }
            // Archived source history is read-only: it carries no payments and claims no
            // source transaction a live document may need.
            if((string)$inv['status']===self::ARCHIVED){throw new DomainException('invoice_archived');}
            $proven=self::proveHistoricalPayments((string)$inv['kind'],$paid,(string)$inv['currency'],$rows);
            if($proven===[]){throw new DomainException('historical_payment_incomplete');}
            $claims=[];
            foreach($proven as $p){
                $claims[$p['sourceId']]=hash('sha256',json_encode(['librefinance.historical-claim.v1',
                    $source['system'],$source['companyId'],$source['instanceId'],$p['sourceId']],
                    JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
            }
            // Bounded reverse lookup of every claim on these namespaced source transactions.
            $q=$this->db->getQueryBuilder();
            $q->select('invoice_id','source_tx_id')->from('lfi_hist_payments')
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('claim_hash',$q->createNamedParameter(array_values($claims),\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->setMaxResults(self::HISTORICAL_PAYMENT_MAX_ROWS+1);
            foreach($q->executeQuery()->fetchAllAssociative() as $claim){
                if((int)$claim['invoice_id']!==$invoiceId){
                    throw new DomainException('historical_payment_multiply_claimed');
                }
            }
            $existing=$this->historicalPaymentRows($spaceId,$invoiceId);
            if($existing!==[]){
                if($existing!==$proven){throw new DomainException('historical_payment_conflict');}
                $this->commitTransaction();
                return ['recorded'=>0,'replayed'=>true,'totalMinor'=>$paid];
            }
            $accounts=array_values(array_unique(array_column($proven,'accountId')));
            $q=$this->db->getQueryBuilder();
            $q->select('id')->from('lf_accounts')
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id',$q->createNamedParameter($accounts,IQueryBuilder::PARAM_INT_ARRAY)));
            if(count($q->executeQuery()->fetchAllAssociative())!==count($accounts)){
                throw new DomainException('historical_payment_account_unknown');
            }
            foreach($proven as $p){
                $this->insert('lfi_hist_payments',['space_id'=>$spaceId,'invoice_id'=>$invoiceId,
                    'source_tx_id'=>$p['sourceId'],'booking_date'=>$p['bookingDate'],
                    'direction'=>$p['direction'],'amount_minor'=>$p['amountMinor'],
                    'currency'=>$p['currency'],'scale'=>$p['scale'],'account_id'=>$p['accountId'],
                    'source_system'=>$source['system'],'source_company_id'=>$source['companyId'],
                    'source_instance_id'=>$source['instanceId'],'claim_hash'=>$claims[$p['sourceId']],
                    'created_by'=>$uid,'created_at'=>time()]);
            }
            $this->audit($spaceId,$invoiceId,'invoice.historical_payments_recorded');
            $this->commitTransaction();
            return ['recorded'=>count($proven),'replayed'=>false,'totalMinor'=>$paid];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /** Immutable source_paid_minor of an imported document; null when it has no origin evidence. */
    private function originPaid(int $spaceId,int $invoiceId):?int {
        $q=$this->db->getQueryBuilder();
        $q->select('source_paid_minor')->from('lfi_bill_origins')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        $paid=$q->executeQuery()->fetchOne();
        return $paid===false?null:(int)$paid;
    }

    /** @return list<array{sourceId:string,bookingDate:string,direction:string,amountMinor:int,currency:string,scale:int,accountId:int}> */
    private function historicalPaymentRows(int $spaceId,int $invoiceId):array {
        $q=$this->db->getQueryBuilder();
        $q->select('source_tx_id','booking_date','direction','amount_minor','currency','scale','account_id')
            ->from('lfi_hist_payments')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->orderBy('booking_date','ASC')->addOrderBy('source_tx_id','ASC')
            ->setMaxResults(self::HISTORICAL_PAYMENT_MAX_ROWS+1);
        $out=[];
        foreach($q->executeQuery()->fetchAllAssociative() as $r){
            $out[]=['sourceId'=>(string)$r['source_tx_id'],'bookingDate'=>(string)$r['booking_date'],
                'direction'=>(string)$r['direction'],'amountMinor'=>(int)$r['amount_minor'],
                'currency'=>(string)$r['currency'],'scale'=>(int)$r['scale'],'accountId'=>(int)$r['account_id']];
        }
        // Same byte order as the proven rows: database collations (e.g. PostgreSQL locales) may
        // order source IDs differently, which would turn an exact replay into a false conflict.
        usort($out,static fn(array $a,array $b):int=>strcmp($a['bookingDate']."\0".$a['sourceId'],
            $b['bookingDate']."\0".$b['sourceId']));
        return $out;
    }

    /**
     * Read-only dated source history of an imported document; null when none is
     * proven. The stored group is re-proven against the immutable source_paid_minor
     * on every read, so an incomplete or inconsistent group is never shown. It is
     * source evidence, not a live payment: it changes no outstanding amount.
     *
     * @return array{source:string,live:bool,totalMinor:int,payments:list<array<string,mixed>>}|null
     */
    private function historicalPaymentDetail(int $spaceId,int $invoiceId,string $kind,string $currency,int $paid):?array {
        if($paid<=0){return null;}
        $rows=$this->historicalPaymentRows($spaceId,$invoiceId);
        if($rows===[]){return null;}
        try{
            $proven=self::proveHistoricalPayments($kind,$paid,$currency,$rows);
        }catch(DomainException){
            return null;
        }
        return ['source'=>'historical','live'=>false,'totalMinor'=>$paid,'payments'=>$proven];
    }

    /**
     * Read-only original-document evidence of an imported document; null when the
     * document was not imported. Legacy rows read missing columns as null.
     *
     * @return array{number:?string,notes:?string,orderReference:?string,status:string,reference:?string,deletedAt?:string}|null
     */
    private function sourceEvidence(int $spaceId,int $invoiceId):?array {
        $q=$this->db->getQueryBuilder();
        $q->select('source_status','source_reference','source_number','source_notes','source_order_reference',
            'source_deleted_at')
            ->from('lfi_bill_origins')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        $row=$q->executeQuery()->fetchAssociative();
        if($row===false){return null;}
        $evidence=['number'=>$row['source_number']!==null?(string)$row['source_number']:null,
            'notes'=>$row['source_notes']!==null?(string)$row['source_notes']:null,
            'orderReference'=>$row['source_order_reference']!==null?(string)$row['source_order_reference']:null,
            'status'=>(string)$row['source_status'],
            'reference'=>$row['source_reference']!==null?(string)$row['source_reference']:null];
        // Only archived history carries its deletion instant; live evidence keeps its previous shape.
        if($row['source_deleted_at']!==null){$evidence['deletedAt']=(string)$row['source_deleted_at'];}
        return $evidence;
    }

    /**
     * The invoice is operational. Draft creation never posts a journal or
     * issues a government document. Tax rules are snapshots as of issue_on.
     *
     * @param list<array<string,mixed>> $lines
     */
    public function create(int $spaceId,string $number,string $kind,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region=null,
        array $customFields=[],?int $attributedContactId=null,bool $attributedContactGiven=false):array {
        // Module fields that name a default on the contact take it, unless the request gives them.
        // The native supplier default (lf_contacts.default_attributed_contact_id) is no longer
        // applied: it is kept only for the transitional copy into module fields.
        if(in_array($kind,['invoice','bill'],true)){
            $customFields=$this->customFields->withContactDefaults($spaceId,$kind,$contactId,$customFields);
        }
        return $this->createDraft($spaceId,$number,$kind,$contactId,$issueOn,$dueOn,$lines,
            $country,$region,$customFields,false,false,$attributedContactId);
    }

    /**
     * The historical path alone may carry signed, evidenced adjustments and reference an archived contact.
     * A module bill ($recorded) is a live document that may carry signed adjustment lines and the
     * withholding amounts its module recorded, never a rate-based guess.
     */
    private function createDraft(int $spaceId,string $number,string $kind,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region,
        array $customFields,bool $historical,bool $recorded=false,?int $attributedContactId=null,
        bool $useSupplierDefault=false):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $number=strtoupper(trim($number, ' '));
        if(!preg_match('~^[A-Z0-9_./: -]{2,80}$~D',$number)){throw new DomainException('invalid_invoice_number');}
        if(!in_array($kind,['invoice','bill'],true)){throw new DomainException('invalid_invoice_kind');}
        ['country'=>$country,'region'=>$region,'details'=>$details,'totals'=>$totals,
            'currency'=>$currency,'custom'=>$custom,'lineCustom'=>$lineCustom]=$this->prepareDraft($spaceId,$kind,0,true,
            $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields,$historical,$recorded);
        $this->db->beginTransaction();
        try{
            // The supplier default and the attributed contacts are read in the same transaction as the write.
            $attributedContactId=AttributedCustomerService::forNewDocument($kind,!$useSupplierDefault,$attributedContactId,
                $useSupplierDefault&&$kind==='bill'?$this->attribution->supplierDefault($spaceId,$contactId):null);
            $this->attribution->requireDocumentAttribution($spaceId,$attributedContactId,
                array_column($details,'attributed_contact_id'),$contactId);
            // Authoritative re-validation inside the transaction, serialized with
            // required-definition creation (the prepareDraft result is only a fast pre-check).
            $custom=$this->customFields->validateValues($spaceId,$customFields,true,0,$kind,true);
            $this->customFields->requireLineContacts($spaceId,$kind,$lineCustom);
            $this->insert('lfi_invoices',[
                'space_id'=>$spaceId,'number'=>$number,'kind'=>$kind,'status'=>'draft',
                'contact_id'=>$contactId,'currency'=>$currency,
                'issue_on'=>$issueOn,'due_on'=>$dueOn,'country'=>$country,'region'=>$region,
                'subtotal_minor'=>$totals['baseMinor'],'tax_minor'=>$totals['taxMinor'],
                'withheld_minor'=>$totals['withheldMinor'],'total_minor'=>$totals['totalMinor'],
                'attributed_contact_id'=>$attributedContactId,
                'paid_minor'=>0,'version'=>0,'created_by'=>$this->uid(),
                'created_at'=>time(),'issued_at'=>null,
            ]);
            $id=(int)$this->db->lastInsertId('*PREFIX*lfi_invoices');
            $lineIds=$this->insertLines($spaceId,$id,$details);
            $this->saveLineValues($spaceId,$kind,[],$lineIds,
                CustomFieldService::carryLineValues([],$lines,[],$lineCustom));
            $this->customFields->saveValues($spaceId,$id,$custom,$kind);
            $this->audit($spaceId,$id,'invoice.created');
            $this->db->commit();
            return ['id'=>$id,'number'=>$number,'status'=>'draft','currency'=>$currency,
                'country'=>$country,'region'=>$region,
                'subtotalMinor'=>$totals['baseMinor'],'taxMinor'=>$totals['taxMinor'],
                'withheldMinor'=>$totals['withheldMinor'],'totalMinor'=>$totals['totalMinor'],
                'attributedContactId'=>$attributedContactId];
        } catch(\Throwable $e){
            $this->db->rollBack();
            if($e instanceof \OCP\DB\Exception &&
                $e->getReason()===\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION){
                throw new DomainException('invoice_number_conflict',previous:$e);
            }
            throw $this->asConcurrent($e);
        }
    }

    /**
     * Revisioned correction of a draft. Validation is shared with create();
     * the number, kind and document ID (source identity) never change.
     *
     * @param list<array<string,mixed>> $lines
     */
    public function update(int $spaceId,int $invoiceId,int $expectedVersion,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region=null,
        array $customFields=[],?int $attributedContactId=null,bool $attributedContactGiven=false):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $current=$this->find($spaceId,$invoiceId);
        if(!$current){throw new DomainException('invoice_not_found');}
        InvoiceDraftRevision::assertEditable($current,$expectedVersion);
        $kind=(string)$current['kind'];
        ['country'=>$country,'region'=>$region,'details'=>$details,'totals'=>$totals,
            'currency'=>$currency,'custom'=>$custom,'lineCustom'=>$lineCustom]=$this->prepareDraft($spaceId,$kind,$invoiceId,false,
            $contactId,$issueOn,$dueOn,$lines,$country,$region,$customFields);
        $this->db->beginTransaction();
        try{
            $locked=$this->find($spaceId,$invoiceId);
            if(!$locked){throw new DomainException('invoice_not_found');}
            $next=InvoiceDraftRevision::assertEditable($locked,$expectedVersion);
            $storedAttribution=$locked['attributed_contact_id']!==null?(int)$locked['attributed_contact_id']:null;
            // A request without an attributed customer keeps the document's one.
            if(!$attributedContactGiven){
                $attributedContactId=$storedAttribution;
            }
            // Only changed attributions must name active contacts: an unchanged one archived since
            // does not block correcting the draft.
            $this->attribution->requireDocumentAttributionChange($spaceId,$attributedContactId,
                array_column($details,'attributed_contact_id'),$contactId,$storedAttribution,
                $this->storedLineAttributions($spaceId,$invoiceId));
            // The contacts the items name, read again in the transaction that writes them.
            $this->customFields->requireLineContacts($spaceId,$kind,$lineCustom);
            // Compare-and-swap shared with issue(): exactly one of an edit and
            // an issue can move this draft version.
            $q=$this->db->getQueryBuilder();
            $affected=$q->update('lfi_invoices')
                ->set('contact_id',$q->createNamedParameter($contactId,IQueryBuilder::PARAM_INT))
                ->set('currency',$q->createNamedParameter($currency))
                ->set('issue_on',$q->createNamedParameter($issueOn))
                ->set('due_on',$q->createNamedParameter($dueOn))
                ->set('country',$q->createNamedParameter($country))
                ->set('region',$q->createNamedParameter($region,$region===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_STR))
                ->set('subtotal_minor',$q->createNamedParameter($totals['baseMinor'],IQueryBuilder::PARAM_INT))
                ->set('tax_minor',$q->createNamedParameter($totals['taxMinor'],IQueryBuilder::PARAM_INT))
                ->set('withheld_minor',$q->createNamedParameter($totals['withheldMinor'],IQueryBuilder::PARAM_INT))
                ->set('total_minor',$q->createNamedParameter($totals['totalMinor'],IQueryBuilder::PARAM_INT))
                ->set('attributed_contact_id',$q->createNamedParameter($attributedContactId,
                    $attributedContactId===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_INT))
                ->set('version',$q->createNamedParameter($next,IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status',$q->createNamedParameter(InvoiceDraftRevision::DRAFT_STATUS)))
                ->andWhere($q->expr()->eq('version',$q->createNamedParameter($expectedVersion,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('issued_at'))
                ->executeStatement();
            if($affected!==1){throw new DomainException('invoice_concurrent_change');}
            // The lines are rewritten (new ids): their custom field values follow the stored line each
            // request line names by id (by position when none does), see CustomFieldService::carryLineValues().
            $oldLineIds=$this->storedLineIds($spaceId,$invoiceId);
            $storedLineValues=$this->customFields->storedLineValues($spaceId,$kind,$oldLineIds);
            $d=$this->db->getQueryBuilder();
            $d->delete('lfi_invoice_lines')
                ->where($d->expr()->eq('space_id',$d->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($d->expr()->eq('invoice_id',$d->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            $lineIds=$this->insertLines($spaceId,$invoiceId,$details);
            $this->saveLineValues($spaceId,$kind,$oldLineIds,$lineIds,
                CustomFieldService::carryLineValues($oldLineIds,$lines,$storedLineValues,$lineCustom));
            $this->customFields->saveValues($spaceId,$invoiceId,$custom,$kind);
            $this->audit($spaceId,$invoiceId,'invoice.draft_updated');
            $this->commitTransaction();
            return ['id'=>$invoiceId,'number'=>(string)$locked['number'],'status'=>'draft',
                'version'=>$next,'currency'=>$currency,'country'=>$country,'region'=>$region,
                'subtotalMinor'=>$totals['baseMinor'],'taxMinor'=>$totals['taxMinor'],
                'withheldMinor'=>$totals['withheldMinor'],'totalMinor'=>$totals['totalMinor'],
                'attributedContactId'=>$attributedContactId];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /**
     * Revisioned removal of a draft from the active worklist. The row is never
     * physically deleted: it becomes an audited tombstone (status 'removed')
     * that keeps its ID, number and lines, so source identity stays stable and
     * the unique document number stays reserved. Issued documents are refused.
     */
    public function remove(int $spaceId,int $invoiceId,int $expectedVersion):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->uid();
        $this->db->beginTransaction();
        try{
            $locked=$this->find($spaceId,$invoiceId);
            if(!$locked){throw new DomainException('invoice_not_found');}
            $referenced=$this->count('lfi_audit',$spaceId,$invoiceId)>0;
            $plan=InvoiceDraftRevision::assertRemovable($locked,$expectedVersion,
                $this->dependencyEvidence($spaceId,$invoiceId),$referenced);
            // Same compare-and-swap as issue(): exactly one of a removal and
            // an issue can leave the draft state, so nothing is posted twice.
            $q=$this->db->getQueryBuilder();
            $affected=$q->update('lfi_invoices')
                ->set('status',$q->createNamedParameter(self::REMOVED))
                ->set('version',$q->createNamedParameter($plan['nextVersion'],IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status',$q->createNamedParameter(InvoiceDraftRevision::DRAFT_STATUS)))
                ->andWhere($q->expr()->eq('version',$q->createNamedParameter($expectedVersion,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->isNull('issued_at'))
                ->executeStatement();
            if($affected!==1){throw new DomainException('invoice_concurrent_change');}
            $this->audit($spaceId,$invoiceId,'invoice.draft_removed');
            $this->commitTransaction();
            return ['id'=>$invoiceId,'number'=>(string)$locked['number'],'status'=>self::REMOVED,
                'version'=>$plan['nextVersion'],'disposition'=>$plan['disposition']];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /**
     * Commercial cancellation of an issued, unpaid document and its linked
     * obligation, with an audited reason. One transaction updates the document
     * (status, version), the obligation (status, version) and the audit row.
     * Lines, totals, tax snapshots, issue date and origin identity are never
     * touched. An accrual journal of the document, if any, is reversed. It is
     * not a fiscal cancellation: nothing is transmitted, refunded or reversed.
     */
    public function cancel(int $spaceId,int $invoiceId,int $expectedVersion,string $reason):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->uid();
        $reason=self::normalizeReason($reason);
        $this->db->beginTransaction();
        try{
            $locked=$this->find($spaceId,$invoiceId);
            if(!$locked){throw new DomainException('invoice_not_found');}
            $evidence=$this->dependencyEvidence($spaceId,$invoiceId)
                +['historical_paid'=>$this->historicalPaid($spaceId,$invoiceId)];
            $plan=self::assertCancellable($locked,$expectedVersion,$reason,$evidence);
            // Same compare-and-swap as allocate(): a competing allocation or
            // edit bumps the version, so exactly one writer leaves 'issued'.
            $q=$this->db->getQueryBuilder();
            $affected=$q->update('lfi_invoices')
                ->set('status',$q->createNamedParameter(self::CANCELLED))
                ->set('version',$q->createNamedParameter($plan['nextVersion'],IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status',$q->createNamedParameter('issued')))
                ->andWhere($q->expr()->eq('version',$q->createNamedParameter($expectedVersion,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('paid_minor',$q->createNamedParameter(0,IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            if($affected!==1){throw new DomainException('invoice_concurrent_change');}
            $obligation=$this->obligations->cancelForInvoice($spaceId,$invoiceId,(int)$locked['total_minor']);
            $this->audit($spaceId,$invoiceId,'invoice.cancelled',$reason);
            $this->commitTransaction();
            $this->accruals->sync($spaceId,$invoiceId);
            return ['id'=>$invoiceId,'number'=>(string)$locked['number'],'kind'=>(string)$locked['kind'],
                'status'=>self::CANCELLED,'version'=>$plan['nextVersion'],
                'obligationId'=>$obligation['obligationId'],'obligationStatus'=>'cancelled',
                'obligationVersion'=>$obligation['version'],'reason'=>$reason,
                'fiscalCancellation'=>false];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /** Trimmed, single-purpose reason: 1..REASON_MAX_LENGTH valid UTF-8 characters, no control characters. */
    public static function normalizeReason(string $reason):string {
        $reason=trim($reason);
        if($reason===''||preg_match('//u',$reason)!==1||preg_match('/\p{Cc}/u',$reason)===1
            ||mb_strlen($reason)>self::REASON_MAX_LENGTH){
            throw new DomainException('invalid_cancellation_reason');
        }
        return $reason;
    }

    /**
     * Pure precondition contract for cancelling an issued unpaid document. It
     * evaluates a row snapshot and caller-supplied evidence counts only; the
     * caller must still re-read inside a transaction and apply the returned
     * version through a compare-and-swap UPDATE.
     *
     * @param array<string,mixed> $invoice row with status, version, paid_minor, issued_at
     * @param array<string,mixed> $evidence counts: obligations (exactly 1), allocations,
     *        journals, settlements, historical_paid (all 0)
     * @return array{nextVersion:int,reason:string}
     */
    public static function assertCancellable(array $invoice,int $expectedVersion,string $reason,array $evidence):array {
        if($expectedVersion<0){throw new DomainException('invalid_invoice_version');}
        $reason=self::normalizeReason($reason);
        if(($invoice['status']??null)!=='issued'){throw new DomainException('invoice_not_cancellable');}
        $paid=$invoice['paid_minor']??0;
        if(is_string($paid)&&preg_match('/^(0|-?[1-9]\d*)$/',$paid)===1){$paid=(int)$paid;}
        if(($invoice['issued_at']??null)===null||$paid!==0){
            throw new DomainException('invoice_not_cancellable');
        }
        $version=$invoice['version']??null;
        if(is_string($version)&&preg_match('/^(0|[1-9]\d*)$/',$version)===1){$version=(int)$version;}
        if(!is_int($version)||$version<0){throw new DomainException('invalid_invoice_version');}
        if($version!==$expectedVersion){throw new DomainException('invoice_concurrent_change');}
        foreach(['obligations','allocations','journals','settlements','historical_paid'] as $key){
            if(!array_key_exists($key,$evidence)){
                // Missing evidence is unknown, never treated as absent.
                throw new DomainException('invoice_dependency_unknown');
            }
            if(!is_int($evidence[$key])||$evidence[$key]<0){
                throw new DomainException('invalid_invoice_dependency');
            }
        }
        if($evidence['obligations']===0){throw new DomainException('invoice_obligation_unlinked');}
        if($evidence['obligations']!==1){throw new DomainException('invoice_obligation_mismatch');}
        foreach(['allocations','journals','settlements','historical_paid'] as $key){
            if($evidence[$key]>0){throw new DomainException('invoice_has_dependents');}
        }
        return ['nextVersion'=>$version+1,'reason'=>$reason];
    }

    /** @return array{reason:string,cancelledBy:string,cancelledAt:int,fiscalCancellation:bool}|null */
    private function cancellationEvidence(int $spaceId,int $invoiceId):?array {
        $q=$this->db->getQueryBuilder();
        $q->select('actor_uid','occurred_at','reason')->from('lfi_audit')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('action',$q->createNamedParameter('invoice.cancelled')))
            ->orderBy('id','DESC')->setMaxResults(1);
        $row=$q->executeQuery()->fetchAssociative();
        if(!$row){return null;}
        return ['reason'=>(string)($row['reason']??''),'cancelledBy'=>(string)$row['actor_uid'],
            'cancelledAt'=>(int)$row['occurred_at'],'fiscalCancellation'=>false];
    }

    /**
     * A database-level lock conflict (deadlock, lock timeout, serialization
     * failure) against a competing issue/edit/removal means this writer lost
     * the race; report it as the same stale-revision outcome, not a server error.
     */
    private function abortTransaction(\Throwable $e):\Throwable {
        $concurrent=$this->asConcurrent($e);
        if($this->commitFailed){
            // DBAL decrements its nesting level even when commit() fails, so
            // inTransaction() is false while SQLite may still hold the writer
            // lock. Try a rollback, then discard the connection so the lock
            // cannot outlive this request.
            $this->commitFailed=false;
            try{$this->db->rollBack();}catch(\Throwable){}
            if(method_exists($this->db,'close')){
                try{$this->db->close();}catch(\Throwable){}
            }
            return $concurrent;
        }
        if(!$this->db->inTransaction()){return $concurrent;}
        try{
            $this->db->rollBack();
        }catch(\Throwable $rollback){
            // A deadlock victim was already rolled back by the engine, so the
            // failed cleanup must not replace the 409 outcome. Any other
            // cleanup failure (including after a statement-level lock
            // timeout, where the transaction is still active) propagates.
            if(!$this->engineEndedTransaction($e)){throw $rollback;}
        }
        return $concurrent;
    }

    private bool $commitFailed=false;

    private function commitTransaction():void {
        try{
            $this->db->commit();
        }catch(\Throwable $e){
            $this->commitFailed=true;
            throw $e;
        }
    }

    private function engineEndedTransaction(\Throwable $e):bool {
        if(!($e instanceof \OCP\DB\Exception)){return false;}
        $message=strtolower($e->getMessage());
        return $e->getReason()===\OCP\DB\Exception::REASON_DEADLOCK
            ||str_contains($message,'deadlock');
    }

    private function asConcurrent(\Throwable $e):\Throwable {
        if(!($e instanceof \OCP\DB\Exception)){return $e;}
        $reason=$e->getReason();
        $message=strtolower($e->getMessage());
        if($reason===\OCP\DB\Exception::REASON_DEADLOCK
            ||$reason===\OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT
            ||str_contains($message,'deadlock')||str_contains($message,'database is locked')
            ||str_contains($message,'could not serialize')||str_contains($message,'lock wait timeout')
            ||$this->hasLockNotAvailableState($e)){
            return new DomainException('invoice_concurrent_change',previous:$e);
        }
        return $e;
    }

    /** PostgreSQL lock_timeout / lock_not_available (SQLSTATE 55P03). */
    private function hasLockNotAvailableState(\Throwable $e):bool {
        for($i=0;$e!==null&&$i<8;$i++,$e=$e->getPrevious()){
            if(method_exists($e,'getSQLState')&&$e->getSQLState()==='55P03'){return true;}
            if(str_contains((string)$e->getMessage(),'55P03')){return true;}
        }
        return false;
    }

    /** @return array<string,int> */
    private function dependencyEvidence(int $spaceId,int $invoiceId):array {
        $q=$this->db->getQueryBuilder();
        $q->select('obligation_id')->from('lf_invoice_obligation_links')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        $obligationIds=array_map('intval',$q->executeQuery()->fetchFirstColumn());
        $settlements=0;
        if($obligationIds!==[]){
            $s=$this->db->getQueryBuilder();
            $s->select($s->func()->count('*'))->from('lfob_settlements')
                ->where($s->expr()->eq('space_id',$s->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($s->expr()->in('obligation_id',$s->createNamedParameter($obligationIds,IQueryBuilder::PARAM_INT_ARRAY)));
            $settlements=(int)$s->executeQuery()->fetchOne();
        }
        $c=$this->db->getQueryBuilder();
        $c->select($c->func()->count('*'))->from('lf_journal_claims')
            ->where($c->expr()->eq('space_id',$c->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($c->expr()->eq('module_id',$c->createNamedParameter(self::MODULE)))
            ->andWhere($c->expr()->eq('reference',$c->createNamedParameter('invoice:'.$invoiceId)));
        return [
            'obligations'=>count($obligationIds),
            'allocations'=>$this->count('lfi_allocations',$spaceId,$invoiceId),
            'journals'=>(int)$c->executeQuery()->fetchOne(),
            // Invoices are operational (isFiscalDocument=false); no fiscal
            // document store exists, so there is no evidence to count.
            'fiscal_documents'=>0,
            'settlements'=>$settlements,
        ];
    }

    private function count(string $table,int $spaceId,int $invoiceId):int {
        $q=$this->db->getQueryBuilder();
        $q->select($q->func()->count('*'))->from($table)
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /**
     * Shared draft validation for create() and update(); performs no writes.
     *
     * @param list<array<string,mixed>> $lines
     * @return array<string,mixed>
     */
    private function prepareDraft(int $spaceId,string $kind,int $entityId,bool $isNew,
        int $contactId,string $issueOn,string $dueOn,array $lines,string $country,
        ?string $region,array $customFields,bool $historical=false,bool $recorded=false):array {
        $country=strtoupper(trim($country));
        $region=$region!==null && trim($region)!==''?strtoupper(trim($region)):null;
        if(!preg_match('/^[A-Z]{2}$/',$country)
            ||($region!==null && !preg_match('/^[A-Z0-9-]{1,32}$/',$region))){
            throw new DomainException('invalid_invoice_jurisdiction');
        }
        self::date($issueOn);self::date($dueOn);
        if($dueOn<$issueOn){throw new DomainException('invalid_invoice_period');}
        if($contactId<=0){throw new DomainException('contact_required');}
        // Only the historical import may reference an archived contact; live
        // documents keep requiring an active one.
        if($historical){
            $this->finance->requireHistoricalContact($spaceId,self::MODULE,$contactId,$kind);
        }else{
            $this->finance->requireActiveContact($spaceId,self::MODULE,$contactId,$kind);
        }
        ['details'=>$details,'totals'=>$totals]=$this->calculateLines($spaceId,$issueOn,$lines,$country,$region,$historical,$recorded);
        $currency=$this->finance->currency($spaceId,self::MODULE);
        $custom=$this->customFields->validateValues($spaceId,$customFields,$isNew,$entityId,$kind);
        $lineCustom=$this->customFields->validateLineValues($spaceId,$kind,array_values($lines));
        return ['country'=>$country,'region'=>$region,'details'=>$details,'totals'=>$totals,
            'currency'=>$currency,'custom'=>$custom,'lineCustom'=>$lineCustom];
    }

    /**
     * Native exact line, tax-snapshot and total calculation shared by draft
     * validation and the read-only historical-bill preview; performs no writes.
     *
     * @param list<array<string,mixed>> $lines
     * @return array{details:list<array<string,mixed>>,totals:array<string,int>}
     */
    private function calculateLines(int $spaceId,string $issueOn,array $lines,string $country,
        ?string $region,bool $historical=false,bool $recorded=false):array {
        if(count($lines)<1 || count($lines)>self::MAX_LINES){throw new DomainException('invalid_invoice_lines');}
        $details=[];$totals=['baseMinor'=>0,'taxMinor'=>0,'withheldMinor'=>0,'totalMinor'=>0];
        $recordedComponentIds=[];
        foreach($lines as $index=>$line){
            if(!is_array($line)){throw new DomainException('invalid_invoice_lines');}
            $description=trim((string)($line['description']??''));
            $quantity=$line['quantity']??null;
            $unitPrice=$line['unitPriceMinor']??null;
            $taxId=$line['taxRuleId']??null;
            if($description==='' || mb_strlen($description)>255
                || !is_int($quantity) || !is_int($unitPrice)
                || ($taxId!==null && (!is_int($taxId) || $taxId<=0))){
                throw new DomainException('invalid_invoice_lines');
            }
            // Per-item exception to the document's attributed customer; null inherits it.
            $lineAttribution=AttributedCustomerService::parseId($line['attributedContactId']??null);
            $taxIds=$line['taxRuleIds']??null;
            $discount=$line['discountMinor']??null;
            if(($taxIds!==null || $discount!==null) && $taxId!==null){
                throw new DomainException('unsupported_tax_combination');
            }
            if(array_key_exists('recordedWithholdings',$line)){
                if(!($historical||$recorded) || !is_array($line['recordedWithholdings'])
                    || $taxId!==null || ($taxIds!==null && $taxIds!==[])
                    || ($discount!==null && !is_int($discount)) || $quantity<0){
                    throw new DomainException('invalid_historical_withholding');
                }
                $calculated=TaxCalculator::calculateRecordedWithholding(
                    $quantity,$unitPrice,$discount??0,$line['recordedWithholdings']);
                foreach($line['recordedWithholdings'] as $component){
                    if(isset($recordedComponentIds[$component['source_id']])){
                        throw new DomainException('invalid_historical_withholding');
                    }
                    $recordedComponentIds[$component['source_id']]=true;
                }
                $snapshot=json_encode(['contractVersion'=>$calculated['contractVersion'],
                    'isFiscalDocument'=>false,'grossMinor'=>$calculated['grossMinor'],
                    'discountMinor'=>$calculated['discountMinor'],
                    'recordedWithholdings'=>$line['recordedWithholdings']],JSON_THROW_ON_ERROR);
            } elseif($quantity<0 && ($historical||$recorded)){
                // Explicit evidence of no tax and zero discount; an omitted or
                // null field is absence of evidence, never zero.
                if($taxId!==null || $taxIds!==[] || $discount!==0){
                    throw new DomainException('invalid_historical_adjustment');
                }
                $calculated=TaxCalculator::calculateHistoricalAdjustment($quantity,$unitPrice);
                $snapshot=json_encode(['contractVersion'=>$calculated['contractVersion'],
                    'isFiscalDocument'=>false,'grossMinor'=>$calculated['grossMinor'],
                    'discountMinor'=>0,'components'=>[]],JSON_THROW_ON_ERROR);
            } elseif($taxIds!==null || $discount!==null){
                // Opt-in v1 multi-component contract; legacy lines never reach it.
                if(($taxIds!==null && !is_array($taxIds)) || ($discount!==null && !is_int($discount))){
                    throw new DomainException('invalid_invoice_lines');
                }
                $rules=$this->taxes->rulesForDate($spaceId,$taxIds??[],$issueOn,$country,$region);
                $calculated=TaxCalculator::calculateComponents($quantity,$unitPrice,$discount??0,$rules);
                $rule=null;
                $snapshot=json_encode(['contractVersion'=>$calculated['contractVersion'],
                    'isFiscalDocument'=>false,'grossMinor'=>$calculated['grossMinor'],
                    'discountMinor'=>$calculated['discountMinor'],
                    'rules'=>$rules,'components'=>$calculated['components']],JSON_THROW_ON_ERROR);
            } else {
                $rule=$taxId!==null?$this->taxes->ruleForDate($spaceId,$taxId,$issueOn,$country,$region):null;
                $calculated=TaxCalculator::calculate($quantity,$unitPrice,$rule);
                $snapshot=$rule!==null?json_encode($rule,JSON_THROW_ON_ERROR):null;
            }
            foreach($totals as $key=>$current){
                $value=$current+$calculated[$key];
                if(!$historical && abs($value)>TaxCalculator::MAX_MINOR){throw new DomainException('invalid_invoice_total');}
                $totals[$key]=$value;
            }
            $details[]=[
                'line_no'=>$index+1,'description'=>$description,'quantity'=>$quantity,
                'unit_price_minor'=>$unitPrice,'tax_rule_id'=>$taxId,
                'tax_snapshot'=>$snapshot,
                'base_minor'=>$calculated['baseMinor'],'tax_minor'=>$calculated['taxMinor'],
                'withheld_minor'=>$calculated['withheldMinor'],'total_minor'=>$calculated['totalMinor'],
                'attributed_contact_id'=>$lineAttribution,
            ];
        }
        // Historical signed adjustments can temporarily exceed the final document bound.
        // At most MAX_LINES (1000) independently bounded lines fit safely into a 64-bit accumulator.
        foreach($totals as $total){
            if(abs($total)>TaxCalculator::MAX_MINOR){throw new DomainException('invalid_invoice_total');}
        }
        if($totals['totalMinor']<=0 || $totals['baseMinor']<0){throw new DomainException('invalid_invoice_total');}
        return ['details'=>$details,'totals'=>$totals];
    }

    /**
     * Read-only exact totals of historical bill lines through the native tax
     * calculator, so an import preview compares source amounts to the amounts
     * the core will actually store. Writes nothing.
     *
     * @param list<array<string,mixed>> $lines
     * @return array{baseMinor:int,taxMinor:int,withheldMinor:int,totalMinor:int}
     */
    public function previewTotals(int $spaceId,string $issueOn,array $lines,string $country,
        ?string $region=null,bool $historical=false):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $country=strtoupper(trim($country));
        $region=$region!==null && trim($region)!==''?strtoupper(trim($region)):null;
        if(!preg_match('/^[A-Z]{2}$/',$country)
            ||($region!==null && !preg_match('/^[A-Z0-9-]{1,32}$/',$region))){
            throw new DomainException('invalid_invoice_jurisdiction');
        }
        self::date($issueOn);
        return $this->calculateLines($spaceId,$issueOn,$lines,$country,$region,$historical)['totals'];
    }

    /**
     * Apply one neutral historical purchase bill: a draft through the native
     * create path, its durable origin identity, the commercial issue (never a
     * fiscal document) that builds the payable, and the original-status
     * evidence, all in ONE transaction. The payable carries only the evidenced
     * outstanding amount; the historical paid amount is evidence, never a
     * settlement. No payment, allocation or journal is created. Exact source
     * totals must equal the native calculation or nothing is written.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{subtotalMinor:?int,taxMinor:?int,totalMinor:int,withheldMinor?:?int} $expected
     * @return array<string,mixed>
     */
    public function importHistoricalBill(int $spaceId,string $number,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region,
        string $sourceNamespace,string $sourceCompany,string $sourceRecordId,
        string $sourceStatus,?string $sourceReference,array $expected,int $paidMinor,
        array $sourceEvidence=[],?int $categoryId=null):array {
        return $this->importHistorical('bill',$spaceId,$number,$contactId,$issueOn,$dueOn,
            $lines,$country,$region,$sourceNamespace,$sourceCompany,$sourceRecordId,
            $sourceStatus,$sourceReference,$expected,$paidMinor,$sourceEvidence,$categoryId);
    }

    /**
     * Apply one neutral historical SALES invoice with the same contract as a
     * historical bill: native draft, durable origin identity (resource
     * "invoice"), commercial issue building the receivable with only the
     * evidenced outstanding amount, and original-status evidence. No
     * payment, allocation, journal, fiscal document or collection is created.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{subtotalMinor:?int,taxMinor:?int,totalMinor:int,withheldMinor?:?int} $expected
     * @return array<string,mixed>
     */
    public function importHistoricalInvoice(int $spaceId,string $number,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region,
        string $sourceNamespace,string $sourceCompany,string $sourceRecordId,
        string $sourceStatus,?string $sourceReference,array $expected,int $paidMinor,
        array $sourceEvidence=[],?int $categoryId=null):array {
        return $this->importHistorical('invoice',$spaceId,$number,$contactId,$issueOn,$dueOn,
            $lines,$country,$region,$sourceNamespace,$sourceCompany,$sourceRecordId,
            $sourceStatus,$sourceReference,$expected,$paidMinor,$sourceEvidence,$categoryId);
    }

    /** @return array<string,mixed> */
    private function importHistorical(string $kind,int $spaceId,string $number,int $contactId,
        string $issueOn,string $dueOn,array $lines,string $country,?string $region,
        string $sourceNamespace,string $sourceCompany,string $sourceRecordId,
        string $sourceStatus,?string $sourceReference,array $expected,int $paidMinor,
        array $sourceEvidence=[],?int $categoryId=null):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if($categoryId!==null){
            // Historical classification: an inactive category is accepted, never reactivated.
            $this->finance->requireDocumentCategory($spaceId,self::MODULE,$categoryId,$kind,true);
        }
        // Exact canonical text: no trimming or case-folding; the native number is untouched.
        $evidence=[];
        foreach(['number'=>80,'notes'=>10000,'orderReference'=>80] as $key=>$limit){
            $value=$sourceEvidence[$key]??null;
            // Notes may span lines (tab and line feed); no other control character anywhere.
            $control=$key==='notes'?'/[\x00-\x08\x0B-\x1F\x7F]/':'/[\x00-\x1F\x7F]/';
            if($value!==null && (!is_string($value)||$value===''||mb_strlen($value)>$limit
                ||preg_match($control,$value)===1||preg_match('//u',$value)!==1)){
                throw new DomainException('invalid_source_evidence');
            }
            $evidence[$key]=$value;
        }
        // A document deleted in the source system is imported as archived history: same exact validation of
        // lines, totals and source status/paid evidence, but never issued, cancelled or settled here.
        $deletedAt=$sourceEvidence['deletedAt']??null;
        if($deletedAt!==null){
            $parsed=is_string($deletedAt)?\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$deletedAt,
                new \DateTimeZone('UTC')):false;
            if(!$parsed||$parsed->format('Y-m-d\TH:i:s\Z')!==$deletedAt){
                throw new DomainException('invalid_source_evidence');
            }
        }
        $archived=$deletedAt!==null;
        $totalMinor=(int)$expected['totalMinor'];
        foreach($lines as $line){
            if(is_array($line) && array_key_exists('recordedWithholdings',$line)
                && (!isset($expected['withheldMinor'],$expected['subtotalMinor'],$expected['taxMinor'])
                    || !is_int($expected['withheldMinor']) || !is_int($expected['subtotalMinor'])
                    || !is_int($expected['taxMinor']))){
                throw new DomainException('invalid_historical_withholding');
            }
        }
        // Historical paid documents with explicit full-payment evidence carry
        // zero outstanding without creating allocations, settlements or journals.
        $paidEvidence=$totalMinor>0 && $sourceStatus==='paid' && $paidMinor===$totalMinor;
        // A source draft stays a native draft (no issue, no obligation); a source cancellation is
        // issued and then cancelled through the native flow. Neither may carry payment evidence.
        $unissued=in_array($sourceStatus,['draft','cancelled'],true);
        if($unissued){
            if($paidMinor!==0 || $totalMinor<=0){
                throw new DomainException('import_bill_status_review');
            }
        }elseif(!$paidEvidence && ($paidMinor<0 || $paidMinor>=$totalMinor
            || !in_array($sourceStatus,['open','partial'],true)
            || ($sourceStatus==='open')!==($paidMinor===0))){
            throw new DomainException('import_bill_status_review');
        }
        $this->db->beginTransaction();
        try{
            $draft=$this->createDraft($spaceId,$number,$kind,$contactId,$issueOn,$dueOn,
                $lines,$country,$region,[],true);
            if($draft['totalMinor']!==$totalMinor
                ||($expected['subtotalMinor']!==null && $draft['subtotalMinor']!==$expected['subtotalMinor'])
                ||($expected['taxMinor']!==null && $draft['taxMinor']!==$expected['taxMinor'])
                ||(($expected['withheldMinor']??null)!==null && $draft['withheldMinor']!==$expected['withheldMinor'])){
                throw new DomainException('import_bill_total_mismatch');
            }
            $invoiceId=(int)$draft['id'];
            $this->origins->record($spaceId,$invoiceId,$sourceNamespace,$sourceCompany,
                $kind,$sourceRecordId);
            if($categoryId!==null){
                // Classification only, written before issue so the document's first issued revision carries it.
                // Re-checked inside the transaction, which also locks the category against a concurrent delete.
                $this->finance->requireDocumentCategory($spaceId,self::MODULE,$categoryId,$kind,true);
                $q=$this->db->getQueryBuilder();
                $q->update('lfi_invoices')
                    ->set('category_id',$q->createNamedParameter($categoryId,IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
            $outstanding=($unissued||$archived)?0:$totalMinor-$paidMinor;
            if($archived){
                // Straight from the import draft to read-only history: no issue (no obligation, no
                // issued_at, no party snapshot), no cancellation and no paid state.
                $current=$this->find($spaceId,$invoiceId);
                $q=$this->db->getQueryBuilder();
                $moved=$q->update('lfi_invoices')
                    ->set('status',$q->createNamedParameter(self::ARCHIVED))
                    ->set('version',$q->createNamedParameter((int)$current['version']+1,IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('status',$q->createNamedParameter('draft')))
                    ->andWhere($q->expr()->eq('version',$q->createNamedParameter((int)$current['version'],IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
                if($moved!==1){throw new DomainException('invoice_concurrent_change');}
            }elseif($sourceStatus!=='draft'){
                $this->issue($spaceId,$invoiceId,null,$paidMinor>0?$outstanding:null,false);
            }
            if($sourceStatus==='cancelled' && !$archived){
                $current=$this->find($spaceId,$invoiceId);
                $this->cancel($spaceId,$invoiceId,(int)$current['version'],self::HISTORICAL_CANCELLATION_REASON);
            }
            if($paidEvidence && !$archived){
                // Evidence-only paid state: paid_minor stays 0 (no allocation exists);
                // the historical evidence row below carries the full amount.
                $current=$this->find($spaceId,$invoiceId);
                $q=$this->db->getQueryBuilder();
                $moved=$q->update('lfi_invoices')
                    ->set('status',$q->createNamedParameter('paid'))
                    ->set('version',$q->createNamedParameter((int)$current['version']+1,IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('status',$q->createNamedParameter('issued')))
                    ->andWhere($q->expr()->eq('version',$q->createNamedParameter((int)$current['version'],IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
                if($moved!==1){throw new DomainException('invoice_concurrent_change');}
            }
            $obligationId=($sourceStatus==='draft'||$archived)?null:$this->obligations->linkedObligationId($spaceId,$invoiceId);
            if($obligationId===null && $sourceStatus!=='draft' && !$archived){throw new DomainException('invoice_obligation_unlinked');}
            $this->insert('lfi_bill_origins',[
                'space_id'=>$spaceId,'invoice_id'=>$invoiceId,'obligation_id'=>$obligationId,
                'source_status'=>$sourceStatus,'source_reference'=>$sourceReference,
                'source_number'=>$evidence['number'],'source_notes'=>$evidence['notes'],
                'source_order_reference'=>$evidence['orderReference'],
                'source_total_minor'=>$totalMinor,'source_paid_minor'=>$paidMinor,
                'outstanding_minor'=>$outstanding,'source_deleted_at'=>$deletedAt,'created_by'=>$this->uid(),
                'created_at'=>time(),
            ]);
            $this->audit($spaceId,$invoiceId,$archived
                ?($kind==='bill'?'invoice.historical_bill_archived':'invoice.historical_invoice_archived')
                :($kind==='bill'?'invoice.historical_bill_imported':'invoice.historical_invoice_imported'));
            $this->commitTransaction();
            return ['id'=>$invoiceId,'obligationId'=>$obligationId,'totalMinor'=>$totalMinor,
                'paidEvidenceMinor'=>$paidMinor,'outstandingMinor'=>$outstanding];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /**
     * Create the canonical bills of one module request (ModuleBillRequest::normalize) as normal open
     * payables, all or nothing, in ONE transaction: for each bill the native draft (active contact,
     * native number rule and uniqueness, exact line and recorded-withholding calculation, required
     * custom fields), its leaf expense category, the commercial issue that builds the payable and the
     * party snapshot, the module mapping row and an audit row naming the module. An exact replay of the
     * module's key returns the same documents with replayed=true (decided before any mutable-state
     * reason, so a period closed since then never refuses it); another payload under the key is
     * idempotency_conflict. A new bill dated in a closed fiscal period is fiscal_period_closed.
     * The request is validated and hashed here (ModuleBillRequest::normalize against the book currency).
     * Call it outside an open transaction: inside one, a failure is not re-read for a concurrent replay
     * (the caller's transaction owns the outcome) and the key makes the caller's retry safe.
     *
     * @param list<array<string,mixed>> $bills the module's bills as given
     * @return array{replayed:bool,bills:list<array<string,mixed>>}
     */
    public function createModuleBills(int $spaceId,string $moduleId,string $key,array $bills):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        $this->uid();
        ModuleBillRequest::assertKey($key);
        ['bills'=>$bills,'hash'=>$hash]=ModuleBillRequest::normalize($bills,$this->finance->currency($spaceId,self::MODULE));
        $nested=$this->db->inTransaction();
        $this->db->beginTransaction();
        try{
            $prior=$this->moduleBillRows($spaceId,$moduleId,$key);
            if($prior!==[]){
                $result=$this->replayModuleBills($spaceId,$prior,$hash);
                $this->commitTransaction();
                return $result;
            }
            // Lock order shared with posting: the covering period rows first, in ascending date order.
            $periods=\OCP\Server::get(\OCA\LibreFinance\Service\FiscalPeriodService::class);
            $dates=array_values(array_unique(array_column($bills,'issueOn')));
            sort($dates);
            foreach($dates as $date){
                if($periods->lockPeriodClosed($spaceId,$date)){throw new DomainException('fiscal_period_closed');}
            }
            foreach($bills as $seq=>$bill){
                // Live classification: an active leaf expense category, locked against a concurrent delete.
                $this->finance->requireDocumentCategory($spaceId,self::MODULE,(int)$bill['categoryId'],'bill');
                $draft=$this->createDraft($spaceId,(string)$bill['number'],'bill',(int)$bill['contactId'],
                    (string)$bill['issueOn'],(string)$bill['dueOn'],ModuleBillRequest::nativeLines($bill),
                    (string)$bill['country'],null,[],false,true);
                $invoiceId=(int)$draft['id'];
                $q=$this->db->getQueryBuilder();
                $q->update('lfi_invoices')
                    ->set('category_id',$q->createNamedParameter((int)$bill['categoryId'],IQueryBuilder::PARAM_INT))
                    ->where($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
                $this->issue($spaceId,$invoiceId,(int)$this->find($spaceId,$invoiceId)['version']);
                $this->insert('lfi_module_docs',[
                    'space_id'=>$spaceId,'module_id'=>$moduleId,'op_key'=>$key,'request_hash'=>$hash,
                    'seq'=>$seq,'invoice_id'=>$invoiceId,'reference'=>$bill['reference'],'notes'=>$bill['notes'],
                    'created_by'=>$this->uid(),'created_at'=>time(),
                ]);
                $this->audit($spaceId,$invoiceId,'invoice.module_bill_created',
                    mb_substr($moduleId.($bill['reference']!==null?' '.$bill['reference']:''),0,self::REASON_MAX_LENGTH));
            }
            $result=$this->moduleBillResult($spaceId,$this->moduleBillRows($spaceId,$moduleId,$key),false);
            $this->commitTransaction();
            return $result;
        }catch(\Throwable $e){
            $error=$this->abortTransaction($e);
            // A concurrent identical request may have committed first: only an exact match replays. Inside a
            // caller's transaction the failed state must not be read or replayed: the caller retries.
            if(!$nested && !($e instanceof DomainException && $e->getMessage()==='idempotency_conflict')){
                $prior=$this->moduleBillRows($spaceId,$moduleId,$key);
                if($prior!==[]){return $this->replayModuleBills($spaceId,$prior,$hash);}
            }
            throw $error;
        }
    }

    /**
     * Commercially cancel every bill a module created under one key (a superseded run), all or nothing,
     * through the native cancellation: each must still be issued and unpaid, with no allocation, journal
     * claim or settlement. Bills of the key already cancelled are kept (an exact retry is a no-op); a
     * key the module never used is module_bills_not_found. Documents of other modules or keys, and
     * native documents, are never touched.
     *
     * @return array{bills:list<array<string,mixed>>}
     */
    public function voidModuleBills(int $spaceId,string $moduleId,string $key,string $reason):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $this->uid();
        ModuleBillRequest::assertKey($key);
        $reason=self::normalizeReason($reason);
        $this->db->beginTransaction();
        try{
            $rows=$this->moduleBillRows($spaceId,$moduleId,$key);
            if($rows===[]){throw new DomainException('module_bills_not_found');}
            foreach($rows as $row){
                $invoice=$this->find($spaceId,(int)$row['invoice_id']);
                if(!$invoice){throw new DomainException('invoice_not_found');}
                if($invoice['status']===self::CANCELLED){continue;}
                $this->cancel($spaceId,(int)$row['invoice_id'],(int)$invoice['version'],$reason);
                $this->audit($spaceId,(int)$row['invoice_id'],'invoice.module_bill_voided',
                    mb_substr($moduleId.' '.$key,0,self::REASON_MAX_LENGTH));
            }
            $result=$this->moduleBillResult($spaceId,$rows,false);
            $this->commitTransaction();
            return ['bills'=>$result['bills']];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /** @return list<array<string,mixed>> */
    private function moduleBillRows(int $spaceId,string $moduleId,string $key):array {
        $q=$this->db->getQueryBuilder();
        $q->select('seq','invoice_id','request_hash','reference')->from('lfi_module_docs')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('module_id',$q->createNamedParameter($moduleId)))
            ->andWhere($q->expr()->eq('op_key',$q->createNamedParameter($key)))
            ->orderBy('seq','ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * The documents of an exact retry; never writes, issues or audits.
     * @param list<array<string,mixed>> $rows
     * @return array{replayed:bool,bills:list<array<string,mixed>>}
     */
    private function replayModuleBills(int $spaceId,array $rows,string $hash):array {
        if(!hash_equals((string)$rows[0]['request_hash'],$hash)){
            throw new DomainException('idempotency_conflict');
        }
        return $this->moduleBillResult($spaceId,$rows,true);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{replayed:bool,bills:list<array<string,mixed>>}
     */
    private function moduleBillResult(int $spaceId,array $rows,bool $replayed):array {
        $bills=[];
        foreach($rows as $row){
            $invoice=$this->find($spaceId,(int)$row['invoice_id']);
            if(!$invoice){throw new DomainException('invoice_not_found');}
            $bills[]=['id'=>(int)$invoice['id'],'number'=>(string)$invoice['number'],
                'status'=>(string)$invoice['status'],'contactId'=>(int)$invoice['contact_id'],
                'categoryId'=>$invoice['category_id']!==null?(int)$invoice['category_id']:null,
                'subtotalMinor'=>(int)$invoice['subtotal_minor'],'withheldMinor'=>(int)$invoice['withheld_minor'],
                'totalMinor'=>(int)$invoice['total_minor'],'paidMinor'=>(int)$invoice['paid_minor'],
                'obligationId'=>$this->obligations->linkedObligationId($spaceId,(int)$invoice['id']),
                'reference'=>$row['reference']!==null?(string)$row['reference']:null];
        }
        return ['replayed'=>$replayed,'bills'=>$bills];
    }

    /**
     * Classify a document with a category of its kind (income for a sales
     * invoice, expense for a bill), or clear it with null. Classification only:
     * no amount, status, obligation, allocation or journal changes. Allowed in
     * any status except a removed draft; bound to the revision the caller
     * reviewed and audited.
     *
     * @return array{id:int,category_id:?int,version:int}
     */
    public function setCategory(int $spaceId,int $invoiceId,?int $categoryId,int $expectedVersion):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if($expectedVersion<0){throw new DomainException('invalid_expected_version');}
        if($categoryId!==null && $categoryId<1){throw new DomainException('category_not_found');}
        $this->db->beginTransaction();
        try{
            $kind=null;
            if($categoryId!==null){
                // Lock and validate the category first, so its checks read a fresh snapshot
                // (MySQL/MariaDB REPEATABLE READ) and a concurrent delete cannot orphan the reference.
                $kind=$this->documentKind($spaceId,$invoiceId);
                $this->finance->requireDocumentCategory($spaceId,self::MODULE,$categoryId,$kind);
            }
            $invoice=$this->find($spaceId,$invoiceId);
            if(!$invoice||$invoice['status']===self::REMOVED){throw new DomainException('invoice_not_found');}
            // Archived source history is read-only: it keeps its imported classification.
            if($invoice['status']===self::ARCHIVED){throw new DomainException('invoice_archived');}
            if((int)$invoice['version']!==$expectedVersion){throw new DomainException('invoice_concurrent_change');}
            if($kind!==null&&$kind!==(string)$invoice['kind']){throw new DomainException('invoice_concurrent_change');}
            $current=$invoice['category_id']!==null?(int)$invoice['category_id']:null;
            if($current===$categoryId){
                $this->commitTransaction();
                return ['id'=>$invoiceId,'category_id'=>$current,'version'=>$expectedVersion];
            }
            $q=$this->db->getQueryBuilder();
            $q->update('lfi_invoices')
                ->set('category_id',$q->createNamedParameter($categoryId,$categoryId===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_INT))
                ->set('version',$q->createNamedParameter($expectedVersion+1,IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version',$q->createNamedParameter($expectedVersion,IQueryBuilder::PARAM_INT)));
            if($q->executeStatement()!==1){throw new DomainException('invoice_concurrent_change');}
            $this->audit($spaceId,$invoiceId,'invoice.category_changed');
            $this->commitTransaction();
            $this->accruals->sync($spaceId,$invoiceId);
            return ['id'=>$invoiceId,'category_id'=>$categoryId,'version'=>$expectedVersion+1];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /**
     * Attribute a document to a customer other than its own contact (whose cost or revenue it is), or
     * clear it with null. Management information only: no amount, status, obligation, allocation or
     * journal changes. Same rules as the category: any status except a removed draft or archived
     * history, bound to the revision the caller reviewed and audited. Lines keep their own exceptions.
     *
     * @return array{id:int,attributed_contact_id:?int,version:int}
     */
    public function setAttributedContact(int $spaceId,int $invoiceId,?int $attributedContactId,int $expectedVersion):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if($expectedVersion<0){throw new DomainException('invalid_expected_version');}
        $this->db->beginTransaction();
        try{
            $invoice=$this->find($spaceId,$invoiceId);
            if(!$invoice||$invoice['status']===self::REMOVED){throw new DomainException('invoice_not_found');}
            if($invoice['status']===self::ARCHIVED){throw new DomainException('invoice_archived');}
            if((int)$invoice['version']!==$expectedVersion){throw new DomainException('invoice_concurrent_change');}
            $current=$invoice['attributed_contact_id']!==null?(int)$invoice['attributed_contact_id']:null;
            if($current===$attributedContactId){
                $this->commitTransaction();
                return ['id'=>$invoiceId,'attributed_contact_id'=>$current,'version'=>$expectedVersion];
            }
            if($attributedContactId!==null){
                $this->attribution->requireAttributable($spaceId,$attributedContactId,
                    $invoice['contact_id']!==null?(int)$invoice['contact_id']:null);
            }
            $q=$this->db->getQueryBuilder();
            $q->update('lfi_invoices')
                ->set('attributed_contact_id',$q->createNamedParameter($attributedContactId,
                    $attributedContactId===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_INT))
                ->set('version',$q->createNamedParameter($expectedVersion+1,IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version',$q->createNamedParameter($expectedVersion,IQueryBuilder::PARAM_INT)));
            if($q->executeStatement()!==1){throw new DomainException('invoice_concurrent_change');}
            $this->audit($spaceId,$invoiceId,'invoice.attributed_contact_changed');
            $this->commitTransaction();
            return ['id'=>$invoiceId,'attributed_contact_id'=>$attributedContactId,'version'=>$expectedVersion+1];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /**
     * When $expectedVersion is supplied the confirmation is bound to the
     * revision the approver reviewed; a correction committed since then is
     * rejected as a concurrent change. Omitting it keeps the legacy behavior.
     */
    public function issue(int $spaceId,int $invoiceId,?int $expectedVersion=null,
        ?int $historicalOutstandingMinor=null,bool $captureParty=true):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.issue');
        $this->db->beginTransaction();
        try{
            $inv=$this->find($spaceId,$invoiceId);
            if(!$inv){throw new DomainException('invoice_not_found');}
            if($inv['status']!=='draft'){throw new DomainException('invoice_not_draft');}
            if((string)$inv['currency']!==$this->finance->currency($spaceId,self::MODULE)){
                throw new DomainException('invoice_currency_mismatch');
            }
            if($expectedVersion!==null&&$expectedVersion!==(int)$inv['version']){
                throw new DomainException('invoice_concurrent_change');
            }
            $changed=$this->changeStatus($spaceId,$invoiceId,(int)$inv['version'],'draft','issued');
            if(!$changed){throw new DomainException('invoice_concurrent_change');}
            // Historical imports never invent a verified issue-time identity.
            if($captureParty){$this->capturePartySnapshot($spaceId,$invoiceId,$inv);}
            // The commercial document and its payable/receivable become
            // visible together, or neither becomes visible after a rollback.
            $this->obligations->linkIssuedInvoice($spaceId,$invoiceId,$inv,$historicalOutstandingMinor);
            $this->audit($spaceId,$invoiceId,'invoice.issued');
            $this->commitTransaction();
            $this->accruals->sync($spaceId,$invoiceId);
            return ['id'=>$invoiceId,'status'=>'issued','isFiscalDocument'=>false];
        }catch(\Throwable $e){
            throw $this->abortTransaction($e);
        }
    }

    /**
     * Append the immutable identity of the document's contact inside the open
     * issue transaction. The row is never updated or backfilled; the unique
     * (space, invoice) key makes a conflicting concurrent issue fail.
     *
     * @param array<string,mixed> $inv
     */
    private function capturePartySnapshot(int $spaceId,int $invoiceId,array $inv):void {
        $contactId=(int)($inv['contact_id']??0);
        if($contactId<=0){throw new DomainException('contact_required');}
        $identity=$this->finance->contactIdentitySnapshot($spaceId,self::MODULE,$contactId);
        try{
            $this->insert('lfi_party_snapshots',[
                'space_id'=>$spaceId,'invoice_id'=>$invoiceId,'contact_id'=>$contactId,
                'snapshot_version'=>(int)$identity['version'],
                'identity'=>json_encode($identity,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                'content_hash'=>\OCA\LibreFinance\Service\ContactProfile::snapshotHash($identity),
                'created_by'=>$this->uid(),'created_at'=>time(),
            ]);
        }catch(\OCP\DB\Exception $e){
            if($e->getReason()===\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION){
                throw new DomainException('invoice_concurrent_change',previous:$e);
            }
            throw $e;
        }
    }

    /**
     * Read-only party identity snapshot of one document, separate from the
     * live contact. Requires invoice.read like list(); a document without a
     * verified row (legacy, historical import) is explicitly "unknown".
     *
     * @return array<string,mixed>
     */
    public function partySnapshot(int $spaceId,int $invoiceId):array {
        $this->finance->requireModuleCapability($spaceId,self::MODULE,'invoice.read');
        if($invoiceId<=0||!$this->find($spaceId,$invoiceId)){
            throw new DomainException('invoice_not_found');
        }
        return $this->partySnapshotsFor($spaceId,[$invoiceId])[$invoiceId];
    }

    /**
     * Batched projection in the style of OriginIdentityService::originFor.
     * The caller has already authorized reading the workspace documents.
     *
     * @param list<int> $invoiceIds
     * @return array<int,array<string,mixed>>
     */
    public function partySnapshotsFor(int $spaceId,array $invoiceIds):array {
        $result=[];
        foreach($invoiceIds as $id){
            $result[(int)$id]=['invoiceId'=>(int)$id,'status'=>'unknown','snapshot'=>null];
        }
        if($result===[]){return $result;}
        $q=$this->db->getQueryBuilder();
        $q->select('*')->from('lfi_party_snapshots')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('invoice_id',
                $q->createNamedParameter(array_keys($result),IQueryBuilder::PARAM_INT_ARRAY)));
        foreach($q->executeQuery()->fetchAllAssociative() as $row){
            $identity=json_decode((string)$row['identity'],true);
            if(!is_array($identity)
                ||!hash_equals((string)$row['content_hash'],
                    \OCA\LibreFinance\Service\ContactProfile::snapshotHash($identity))){
                // A row that fails its own hash is not verified evidence.
                continue;
            }
            $id=(int)$row['invoice_id'];
            $result[$id]=['invoiceId'=>$id,'status'=>'verified','snapshot'=>[
                'contactId'=>(int)$row['contact_id'],'version'=>(int)$row['snapshot_version'],
                'name'=>(string)$identity['name'],'kind'=>(string)$identity['kind'],
                'taxId'=>$identity['taxId']??null,'email'=>$identity['email']??null,
                'profile'=>$identity['profile'],'contentHash'=>(string)$row['content_hash'],
                'capturedBy'=>(string)$row['created_by'],'capturedAt'=>(int)$row['created_at'],
            ]];
        }
        return $result;
    }

    /**
     * Record a manual payment allocation. The operation key is optional (legacy
     * keyless callers keep the previous behavior); when present, an exact retry
     * returns the original allocation with replayed=true and no new effect.
     */
    public function allocate(int $spaceId,int $invoiceId,int $bankAccountId,
        int $journalId,int $amountMinor,?string $operationKey=null):array {
        return $this->allocateAttempt($spaceId,$invoiceId,$bankAccountId,$journalId,
            $amountMinor,$operationKey,0);
    }

    private function allocateAttempt(int $spaceId,int $invoiceId,int $bankAccountId,
        int $journalId,int $amountMinor,?string $operationKey,int $attempt):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if($operationKey!==null&&preg_match('/^[A-Za-z0-9_.:-]{12,64}$/D',$operationKey)!==1){
            throw new DomainException('invalid_idempotency_key');
        }
        if($bankAccountId<=0||$journalId<=0||$amountMinor<=0
            ||$amountMinor>TaxCalculator::MAX_MINOR){throw new DomainException('invalid_allocation');}
        $hash=$operationKey===null?null:hash('sha256',
            json_encode([$invoiceId,$bankAccountId,$journalId,$amountMinor],JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try{
            if($operationKey!==null){
                $prior=$this->findAllocationByKey($spaceId,$operationKey);
                if($prior!==null){
                    $result=$this->replayAllocation($spaceId,$prior,(string)$hash);
                    $this->db->commit();
                    return $result;
                }
                // The key of a reversed allocation stays spent: never a second payment under it.
                $r=$this->db->getQueryBuilder();
                $r->select('id')->from('lfi_allocation_reversals')
                    ->where($r->expr()->eq('space_id',$r->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                    ->andWhere($r->expr()->eq('allocation_key',$r->createNamedParameter($operationKey)))
                    ->setMaxResults(1);
                if($r->executeQuery()->fetchOne()!==false){throw new DomainException('allocation_reversed');}
            }
            $inv=$this->find($spaceId,$invoiceId);
            if(!$inv){throw new DomainException('invoice_not_found');}
            if(!in_array($inv['status'],['issued','partially_paid'],true)){
                throw new DomainException('invoice_not_issued');
            }
            $amount=(int)$inv['paid_minor']+$amountMinor;
            // An imported historical partial bill is payable only for its
            // evidenced outstanding amount (total minus historical paid evidence);
            // that evidence is never a settlement and is never paid twice.
            $payableTotal=(int)$inv['total_minor']-$this->historicalPaid($spaceId,$invoiceId);
            if($amount>$payableTotal){throw new DomainException('invoice_overpayment');}
            $signed=$inv['kind']==='invoice'?$amountMinor:-$amountMinor;
            // Lock order shared with posting: covering period first, then the
            // bank account, then the journal and claim rows.
            try{
                $this->finance->lockJournalPeriod($spaceId,self::MODULE,$journalId);
            }catch(DomainException $e){
                if($e->getMessage()==='journal_not_found'){
                    throw new DomainException('journal_posting_not_found',previous:$e);
                }
                throw $e;
            }
            // A reversed journal moved no money in the end: it can never pay a document again,
            // e.g. a replayed allocation after its payment was reversed.
            $r=$this->db->getQueryBuilder();
            $r->select('id')->from('lf_journals')
                ->where($r->expr()->eq('space_id',$r->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($r->expr()->eq('reversed_journal_id',$r->createNamedParameter($journalId,IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            if($r->executeQuery()->fetchOne()!==false){throw new DomainException('journal_reversed');}
            $bankCurrencies=$this->finance->reserveBankAccountsForWrite($spaceId, self::MODULE, [$bankAccountId]);
            if(($bankCurrencies[$bankAccountId]??null)!==(string)$inv['currency']
                ||(string)$inv['currency']!==$this->finance->currency($spaceId,self::MODULE)){
                throw new DomainException('payment_currency_mismatch');
            }
            $this->finance->journalContainsBankPosting($spaceId,self::MODULE,
                $bankAccountId,$journalId,$signed);
            $this->finance->claimJournal($spaceId, self::MODULE, $journalId,
                'invoice:' . $invoiceId);
            $row=[
                'space_id'=>$spaceId,'invoice_id'=>$invoiceId,
                'bank_account_id'=>$bankAccountId,'journal_id'=>$journalId,
                'amount_minor'=>$amountMinor,'created_by'=>$this->uid(),'created_at'=>time(),
            ];
            if($operationKey!==null){$row['operation_key']=$operationKey;$row['request_hash']=$hash;}
            $this->insert('lfi_allocations',$row);
            // Capture the allocation ID immediately after its INSERT: a later
            // UPDATE resets the connection's last insert ID on MySQL/MariaDB.
            $allocationId=(int)$this->db->lastInsertId('*PREFIX*lfi_allocations');
            $newStatus=$amount===$payableTotal?'paid':'partially_paid';
            $q=$this->db->getQueryBuilder();
            $updated=$q->update('lfi_invoices')
                ->set('paid_minor',$q->createNamedParameter($amount,IQueryBuilder::PARAM_INT))
                ->set('status',$q->createNamedParameter($newStatus))
                ->set('version',$q->createNamedParameter((int)$inv['version']+1,IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('version',$q->createNamedParameter((int)$inv['version'],IQueryBuilder::PARAM_INT)))
                ->executeStatement();
            if($updated!==1){throw new DomainException('invoice_concurrent_change');}
            // The only payment writer for invoice-linked receivables. Both
            // financial projections change in the same database transaction.
            $this->obligations->recordInvoiceAllocation(
                $spaceId,$invoiceId,$journalId,$amountMinor,
                (int)$inv['paid_minor']+((int)$inv['total_minor']-$payableTotal),
                (int)$inv['total_minor']);
            $this->accruals->paymentLinked($spaceId,$invoiceId,$journalId,$amountMinor);
            $this->audit($spaceId,$invoiceId,'invoice.allocation_linked');
            $this->db->commit();
            return ['id'=>$allocationId,'invoiceId'=>$invoiceId,'status'=>$newStatus,
                'paidMinor'=>$amount,'ledgerJournalId'=>$journalId,'replayed'=>false];
        }catch(\Throwable $e){
            $this->db->rollBack();
            $unique=$e instanceof \OCP\DB\Exception &&
                $e->getReason()===\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
            // A concurrent identical submission may have committed first:
            // resolve it by key; only an exact match is a replay.
            if($operationKey!==null&&($unique||($e instanceof DomainException
                &&in_array($e->getMessage(),['invoice_concurrent_change','journal_already_claimed',
                    'invoice_not_issued','invoice_overpayment','fiscal_period_closed',
                    'bank_account_not_found'],true)))){
                $prior=$this->findAllocationByKey($spaceId,$operationKey);
                if($prior!==null){
                    return $this->replayAllocation($spaceId,$prior,(string)$hash);
                }
            }
            // A concurrent identical submission holding the locks surfaces as a
            // transient busy denial: re-resolve the key a bounded number of
            // times so the loser replays the winner instead of failing.
            if($operationKey!==null&&$attempt<8&&$e instanceof DomainException
                &&\OCA\LibreFinance\Service\FiscalPeriodService::isRetryableBusy($e)){
                usleep(50000*($attempt+1));
                return $this->allocateAttempt($spaceId,$invoiceId,$bankAccountId,$journalId,
                    $amountMinor,$operationKey,$attempt+1);
            }
            if($unique){
                throw new DomainException('journal_already_allocated',previous:$e);
            }
            throw $e;
        }
    }

    /**
     * Undo one live allocation inside the caller's transaction (PaymentWorkflowService::reverseInvoicePayment,
     * which has already released the journal claim and posted the inverse journal). The allocation row and its
     * obligation settlement are removed, so every reader of allocations and settlements sees the document open
     * again, and one lfi_allocation_reversals row keeps what was undone. Returns the removed allocation and the
     * new state. A reversal journal of 0 means that the movement was only unlinked and stays in the ledger.
     *
     * @return array{allocationId:int,invoiceId:int,journalId:int,bankAccountId:int,amountMinor:int,createdAt:int,status:string,paidMinor:int}
     */
    public function reverseAllocation(int $spaceId,int $invoiceId,int $allocationId,int $journalId,
        int $reversalJournalId,string $reason,string $operationKey,string $requestHash):array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        if(!$this->db->inTransaction()){
            throw new \LogicException('allocation_reversal_requires_transaction');
        }
        $q=$this->db->getQueryBuilder();
        $q->select('id','invoice_id','bank_account_id','journal_id','amount_minor','created_at','operation_key','request_hash')->from('lfi_allocations')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($allocationId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        if($this->db->getDatabaseProvider()!==\OCP\IDBConnection::PLATFORM_SQLITE){$q->forUpdate();}
        $row=$q->executeQuery()->fetchAssociative();
        if(!$row){throw new DomainException('allocation_not_found');}
        if((int)$row['journal_id']!==$journalId){throw new DomainException('invoice_concurrent_change');}
        $amount=(int)$row['amount_minor'];
        $inv=$this->find($spaceId,$invoiceId);
        if(!$inv){throw new DomainException('invoice_not_found');}
        if(!in_array($inv['status'],['partially_paid','paid'],true)||(int)$inv['paid_minor']<$amount){
            throw new DomainException('invoice_not_paid');
        }
        $historical=$this->historicalPaid($spaceId,$invoiceId);
        $paid=(int)$inv['paid_minor']-$amount;
        // Back to the state before the first payment: an imported partial bill stays partially paid.
        $status=$paid===0&&$historical===0?'issued':'partially_paid';
        $d=$this->db->getQueryBuilder();
        $deleted=$d->delete('lfi_allocations')
            ->where($d->expr()->eq('space_id',$d->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($d->expr()->eq('id',$d->createNamedParameter($allocationId,IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if($deleted!==1){throw new DomainException('invoice_concurrent_change');}
        $u=$this->db->getQueryBuilder();
        $updated=$u->update('lfi_invoices')
            ->set('paid_minor',$u->createNamedParameter($paid,IQueryBuilder::PARAM_INT))
            ->set('status',$u->createNamedParameter($status))
            ->set('version',$u->createNamedParameter((int)$inv['version']+1,IQueryBuilder::PARAM_INT))
            ->where($u->expr()->eq('id',$u->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('space_id',$u->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($u->expr()->eq('version',$u->createNamedParameter((int)$inv['version'],IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if($updated!==1){throw new DomainException('invoice_concurrent_change');}
        // The receivable/payable projection moves back in the same transaction.
        $this->obligations->reverseInvoiceAllocation($spaceId,$invoiceId,$journalId,$amount);
        $this->insert('lfi_allocation_reversals',[
            'space_id'=>$spaceId,'invoice_id'=>$invoiceId,'allocation_id'=>$allocationId,
            'bank_account_id'=>(int)$row['bank_account_id'],'journal_id'=>$journalId,
            'reversal_journal_id'=>$reversalJournalId,'amount_minor'=>$amount,
            'allocated_at'=>(int)$row['created_at'],
            'allocation_key'=>$row['operation_key']===null?null:(string)$row['operation_key'],
            'allocation_hash'=>$row['request_hash']===null?null:(string)$row['request_hash'],
            'reason'=>$reason,'operation_key'=>$operationKey,
            'request_hash'=>$requestHash,'created_by'=>$this->uid(),'created_at'=>time(),
        ]);
        if($reversalJournalId===0){
            $this->accruals->paymentUnlinked($spaceId,$invoiceId,$journalId);
        }else{
            $this->accruals->paymentReversed($spaceId,$invoiceId,$journalId,$reversalJournalId,$amount);
        }
        $this->audit($spaceId,$invoiceId,$reversalJournalId===0?'invoice.allocation_unlinked':'invoice.allocation_reversed',$reason);
        return ['allocationId'=>$allocationId,'invoiceId'=>$invoiceId,'journalId'=>$journalId,
            'bankAccountId'=>(int)$row['bank_account_id'],'amountMinor'=>$amount,
            'createdAt'=>(int)$row['created_at'],'status'=>$status,'paidMinor'=>$paid];
    }

    /** @return array<string,mixed>|null */
    private function findAllocationByKey(int $spaceId,string $key):?array {
        $q=$this->db->getQueryBuilder();
        $q->select('id','invoice_id','journal_id','request_hash')->from('lfi_allocations')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key',$q->createNamedParameter($key)));
        return $q->executeQuery()->fetchAssociative()?:null;
    }

    /**
     * Original allocation of an exact retry; a different payload under the
     * same key is a conflict. Never writes, claims, audits or changes balances.
     * @param array<string,mixed> $prior
     * @return array<string,mixed>
     */
    private function replayAllocation(int $spaceId,array $prior,string $hash):array {
        if(!hash_equals((string)$prior['request_hash'],$hash)){
            throw new DomainException('idempotency_conflict');
        }
        $inv=$this->find($spaceId,(int)$prior['invoice_id']);
        if(!$inv){throw new DomainException('invoice_not_found');}
        return ['id'=>(int)$prior['id'],'invoiceId'=>(int)$prior['invoice_id'],
            'status'=>(string)$inv['status'],'paidMinor'=>(int)$inv['paid_minor'],
            'ledgerJournalId'=>(int)$prior['journal_id'],'replayed'=>true];
    }

    /** Historical paid evidence of an imported bill (0 when none); never a settlement. */
    private function historicalPaid(int $spaceId,int $invoiceId):int {
        $q=$this->db->getQueryBuilder();
        $q->select('source_paid_minor')->from('lfi_bill_origins')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        $paid=$q->executeQuery()->fetchOne();
        return $paid===false?0:(int)$paid;
    }

    private function changeStatus(int $spaceId,int $invoiceId,int $version,
        string $from,string $to):bool {
        $q=$this->db->getQueryBuilder();
        $affected=$q->update('lfi_invoices')->set('status',$q->createNamedParameter($to))
            ->set('version',$q->createNamedParameter($version+1,IQueryBuilder::PARAM_INT))
            ->set('issued_at',$q->createNamedParameter(time(),IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('status',$q->createNamedParameter($from)))
            ->andWhere($q->expr()->eq('version',$q->createNamedParameter($version,IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return $affected===1;
    }

    /**
     * The immutable kind of a document, read with a row lock (latest committed row, no
     * consistent-read snapshot on MySQL/MariaDB) so later checks in the transaction stay fresh.
     */
    private function documentKind(int $spaceId,int $invoiceId):string {
        $q=$this->db->getQueryBuilder();
        $q->select('kind')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        if($this->db->getDatabaseProvider()!==\OCP\IDBConnection::PLATFORM_SQLITE){$q->forUpdate();}
        $kind=$q->executeQuery()->fetchOne();
        if($kind===false){throw new DomainException('invoice_not_found');}
        return (string)$kind;
    }

    private function find(int $spaceId,int $invoiceId):?array {
        $q=$this->db->getQueryBuilder();
        $q->select('*')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id',$q->createNamedParameter($invoiceId,IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative()?:null;
    }

    /** @param array<string,int|string|null> $values */
    private function insert(string $table,array $values):void {
        $q=$this->db->getQueryBuilder();$params=[];
        foreach($values as $field=>$value){
            $params[$field]=$q->createNamedParameter($value,$value===null?IQueryBuilder::PARAM_NULL
                :(is_int($value)?IQueryBuilder::PARAM_INT:IQueryBuilder::PARAM_STR));
        }
        $q->insert($table)->values($params)->executeStatement();
    }
    private function audit(int $spaceId,int $invoiceId,string $action,?string $reason=null):void {
        $values=['space_id'=>$spaceId,'invoice_id'=>$invoiceId,'action'=>$action,
            'actor_uid'=>$this->uid(),'occurred_at'=>time()];
        if($reason!==null){$values['reason']=$reason;}
        $this->insert('lfi_audit',$values);
    }
    private function uid():string {
        $uid=$this->session->getUser()?->getUID();
        if(!$uid){throw new DomainException('authentication_required');}
        return $uid;
    }
    private static function date(string $value):void {
        $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$parsed||$parsed->format('Y-m-d')!==$value){throw new DomainException('invalid_date');}
    }
    private static function cast(array $row):array {
        foreach(['id','subtotal_minor','tax_minor','withheld_minor','total_minor','paid_minor','version'] as $field) {
            $row[$field]=(int)$row[$field];
        }
        $row['contact_id']=$row['contact_id']!==null?(int)$row['contact_id']:null;
        foreach(['category_id','attributed_contact_id'] as $field){
            if(array_key_exists($field,$row)){
                $row[$field]=$row[$field]!==null?(int)$row[$field]:null;
            }
        }
        return $row;
    }
}
