<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use OCA\LibreFinance\PublicAPI\RegisterModuleFieldsEvent;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * The module fields that installed apps register (RegisterModuleFieldsEvent), read once per
 * request, and whether the owner app of a field is enabled for the current user.
 */
class ModuleFieldRegistry {
    /** @var list<ModuleFieldDescriptor>|null */
    private ?array $fields = null;
    /** @var array<string,bool> */
    private array $enabled = [];

    public function __construct(
        private IEventDispatcher $events,
        private IAppManager $apps,
        private LoggerInterface $logger,
    ) {}

    /** @return list<ModuleFieldDescriptor> */
    public function fields(): array {
        if ($this->fields === null) {
            $event = new RegisterModuleFieldsEvent();
            try {
                $this->events->dispatchTyped($event);
            } catch (\Throwable $e) {
                // A broken listener (an invalid descriptor) keeps the fields registered before it.
                $this->logger->warning('A module field listener failed', ['exception' => $e]);
            }
            $this->fields = array_values(array_filter($event->fields(),
                fn(ModuleFieldDescriptor $field): bool => $this->ownerEnabled($field->appId)));
        }
        return $this->fields;
    }

    public function ownerEnabled(string $appId): bool {
        return $this->enabled[$appId] ??= $this->apps->isEnabledForUser($appId);
    }
}
