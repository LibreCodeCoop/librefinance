<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Tag of an asset unique in its workspace, its condition and situation, and what each transfer changed. */
final class Version008950Date20270101220000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $assets = $schema->getTable('lfa_assets');
        if (!$assets->hasColumn('reference_key')) {
            // The tag without differences of case and spaces; null without a tag or while it repeats an older one.
            $assets->addColumn('reference_key', 'string', ['notnull' => false, 'length' => 64]);
            $assets->addColumn('asset_condition', 'string', ['notnull' => false, 'length' => 16]);
            $assets->addColumn('situation', 'string', ['notnull' => false, 'length' => 16]);
            $assets->addUniqueIndex(['space_id', 'reference_key'], 'lfa_asset_ref_uq');
        }
        $movements = $schema->getTable('lfa_movements');
        if (!$movements->hasColumn('changes')) {
            $movements->addColumn('changes', 'text', ['notnull' => false]);
        }
        return $schema;
    }

    /** Older assets keep the tags they have; of two equal ones, the first registered holds it. */
    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'space_id', 'reference', 'reference_key')->from('lfa_assets')
            ->where($q->expr()->isNotNull('reference'))->andWhere($q->expr()->neq('status', $q->createNamedParameter('removed')))
            ->orderBy('id', 'ASC');
        $rows = $q->executeQuery()->fetchAllAssociative();
        $used = [];
        foreach ($rows as $row) {
            if ($row['reference_key'] !== null) {
                $used[$row['space_id'] . ':' . $row['reference_key']] = true;
            }
        }
        foreach ($rows as $row) {
            $key = mb_substr(mb_strtoupper((string)preg_replace('/\s+/u', '', (string)$row['reference'])), 0, 64);
            if ($row['reference_key'] !== null || $key === '' || isset($used[$row['space_id'] . ':' . $key])) {
                continue;
            }
            $used[$row['space_id'] . ':' . $key] = true;
            $u = $this->db->getQueryBuilder();
            $u->update('lfa_assets')->set('reference_key', $u->createNamedParameter($key))
                ->where($u->expr()->eq('id', $u->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }
}
