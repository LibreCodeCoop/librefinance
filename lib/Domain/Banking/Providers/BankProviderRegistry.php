<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Banking\Providers;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IUserSession;

final class BankProviderRegistry {
    /** @var ?list<string> Fixed enabled-app set; null means ask Nextcloud. */
    private ?array $assumedEnabled=null;

    public function __construct(private FinanceApi $finance,
        private IEventDispatcher $events,private IAppManager $apps,
        private IUserSession $session,private IDBConnection $db) {}

    /**
     * Copy of this registry that treats exactly these apps as enabled. Lets a
     * test exercise enablement of a provider app that is not installed; the
     * container-built registry always asks Nextcloud.
     * @param list<string> $appIds
     */
    public function withEnabledApps(array $appIds):self {
        $copy=clone $this;
        $copy->assumedEnabled=array_values($appIds);
        return $copy;
    }

    /** Registered provider (no authorization: internal use by the connection service). */
    public function provider(string $providerId):?BankProviderInterface {
        $event=new RegisterBankProvidersEvent();
        $this->events->dispatchTyped($event);
        return $event->providers()[$providerId]??null;
    }

    /** @return array<string,string> display name of each registered provider, by id (no authorization) */
    public function names():array {
        $event=new RegisterBankProvidersEvent();
        $this->events->dispatchTyped($event);
        return array_map(static fn(BankProviderInterface $p):string=>$p->name(),$event->providers());
    }

    /** Enabled for the signed-in user, as listed by list(). */
    public function isEnabledForCurrentUser(string $appId):bool {
        $user=$this->session->getUser();
        if($this->assumedEnabled!==null){
            return $user!==null && in_array($appId,$this->assumedEnabled,true);
        }
        return $user!==null && in_array($appId,$this->apps->getEnabledAppsForUser($user),true);
    }

    /** Enabled, for execution without a user session (group-restricted apps do not count). */
    public function isEnabled(string $appId):bool {
        if($this->assumedEnabled!==null){
            return in_array($appId,$this->assumedEnabled,true);
        }
        return $this->apps->isEnabledForUser($appId);
    }

    public function list(int $spaceId):array {
        $this->finance->requireModuleCapability($spaceId, 'librefinance_banking', 'bank.read');
        $event=new RegisterBankProvidersEvent();
        $this->events->dispatchTyped($event);
        $user=$this->session->getUser();
        $enabled=$this->assumedEnabled??($user!==null?$this->apps->getEnabledAppsForUser($user):[]);
        $counts=$this->connectionCounts($spaceId);
        $none=['active'=>0,'paused'=>0,'revoked'=>0];
        $providers=[['id'=>'csv_manual','name'=>'Importação CSV local',
            'automatic'=>false,'credentialsRequired'=>false,'available'=>true,
            'connections'=>$none]];
        foreach($event->providers() as $p){
            if(in_array($p->appId(),$enabled,true)){
                $providers[]=['id'=>$p->id(),'name'=>$p->name(),
                    'automatic'=>true,'credentialsRequired'=>true,
                    // A configured worker+vault is needed before any bank fetch.
                    'available'=>false,
                    'connections'=>$counts[$p->id()]??$none];
            }
        }
        return ['providers'=>$providers,'automaticSyncEnabled'=>false];
    }

    /** @return array<string,array{active:int,paused:int,revoked:int}> */
    private function connectionCounts(int $spaceId):array {
        $q=$this->db->getQueryBuilder();
        $q->select('provider_id','status')->selectAlias($q->func()->count('*'),'n')
            ->from('lfb_connections')
            ->where($q->expr()->eq('space_id',$q->createNamedParameter($spaceId,IQueryBuilder::PARAM_INT)))
            ->groupBy('provider_id','status');
        $out=[];
        foreach($q->executeQuery()->fetchAllAssociative() as $row){
            $out[(string)$row['provider_id']]??=['active'=>0,'paused'=>0,'revoked'=>0];
            $status=(string)$row['status'];
            if(isset($out[(string)$row['provider_id']][$status])){
                $out[(string)$row['provider_id']][$status]=(int)$row['n'];
            }
        }
        return $out;
    }
}
