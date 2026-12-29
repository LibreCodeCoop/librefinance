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
 * request, and whether the owner app of a field is enabled for the current user. A partial
 * registration (a listener that threw, refused descriptors) never deactivates fields: see
 * complete() and failedApps().
 */
class ModuleFieldRegistry {
    /** @var list<ModuleFieldDescriptor>|null */
    private ?array $fields = null;
    /** @var array<string,bool> */
    private array $enabled = [];
    private bool $complete = true;
    /** @var list<string> */
    private array $failedApps = [];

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
                // A broken listener (an invalid descriptor) keeps the fields registered before it,
                // and listeners after it never ran.
                $this->complete = false;
                $this->logger->warning('A module field listener failed', ['exception' => $e]);
            }
            foreach ($event->errors() as $app => $errors) {
                $this->failedApps[] = $app;
                foreach ($errors as $error) {
                    $this->logger->warning('Module field refused: ' . $error, ['app' => $app]);
                }
            }
            $this->fields = array_values(array_filter($event->fields(),
                fn(ModuleFieldDescriptor $field): bool => $this->ownerEnabled($field->appId)));
        }
        return $this->fields;
    }

    /** Whether every listener ran to its end (false: the registered set may be partial). */
    public function complete(): bool {
        $this->fields();
        return $this->complete;
    }

    /** @return list<string> apps with refused descriptors in this request */
    public function failedApps(): array {
        $this->fields();
        return $this->failedApps;
    }

    public function ownerEnabled(string $appId): bool {
        return $this->enabled[$appId] ??= $this->apps->isEnabledForUser($appId);
    }
}
