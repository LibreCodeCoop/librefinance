<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCA\LibreFinance\Import\Source\AkauntingRestExportSource;
use OCA\LibreFinance\Import\Source\SourceSystem;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Collects migration source providers (ImportSourceInterface contract v1) and
 * classifies each one. It is read-only: it never selects a provider by itself,
 * never grants destination permissions and never writes.
 *
 * Status of a provider (first matching rule wins):
 * - invalid: malformed ID (SourceSystem::valid), app ID, contract version,
 *   formats or capabilities, or a descriptor that throws.
 * - duplicate: the source ID is claimed more than once. Every claimant is
 *   refused; no registration order decides a winner.
 * - incompatible: contract version outside SUPPORTED_CONTRACT_VERSIONS.
 * - disabled: the owning app is not installed and enabled for the current user,
 *   or a required workspace module is disabled in this workspace.
 * - unauthorized: a required workspace module is not visible to the caller's
 *   role (or not installed), so the caller has no authority over it.
 * - available: the only selectable status.
 *
 * Core always additionally requires the built-in `librefinance_import` module.
 */
final class ImportSourceRegistry {
    public const SUPPORTED_CONTRACT_VERSIONS = [1];
    public const CORE_MODULE = 'librefinance_import';

    public function __construct(
        private IEventDispatcher $events,
        private IAppManager $apps,
    ) {}

    /**
     * @param list<array{id:string,enabled:bool}> $modules Modules visible to the caller in the workspace
     * @return list<array{entry:array<string,mixed>,source:?ImportSourceInterface}>
     */
    public function providers(array $modules): array {
        $event = new RegisterImportSourcesEvent();
        $this->events->dispatchTyped($event);
        return self::evaluate(
            array_merge([AkauntingRestExportSource::legacyProvider()], $event->sources()),
            fn(string $appId): bool => $this->apps->isEnabledForUser($appId),
            $modules,
            $event->overflowed(),
        );
    }

    /**
     * Pure classification, independent of the event dispatcher.
     *
     * @param list<mixed> $sources
     * @param callable(string):bool $appEnabled
     * @param list<array{id:string,enabled:bool}> $modules
     * @param bool $overflowed Registrations were dropped: no provider can be trusted, all are refused
     * @return list<array{entry:array<string,mixed>,source:?ImportSourceInterface}>
     */
    public static function evaluate(array $sources, callable $appEnabled, array $modules, bool $overflowed = false): array {
        $state = [];
        foreach ($modules as $module) {
            if (is_array($module) && is_string($module['id'] ?? null)) {
                $state[$module['id']] = ($module['enabled'] ?? false) === true;
            }
        }
        $described = [];
        $claims = [];
        foreach (array_values($sources) as $index => $source) {
            $described[$index] = self::describe($source, $index);
            if ($described[$index]['error'] === null) {
                $claims[$described[$index]['id']] = ($claims[$described[$index]['id']] ?? 0) + 1;
            }
        }
        $result = [];
        foreach ($described as $d) {
            $status = 'available';
            $reason = 'ready';
            if ($d['error'] !== null) {
                [$status, $reason] = ['invalid', $d['error']];
            } elseif ($overflowed) {
                [$status, $reason] = ['invalid', 'registration_overflow'];
            } elseif ($claims[$d['id']] > 1) {
                [$status, $reason] = ['duplicate', 'duplicate_source_id'];
            } elseif (!in_array($d['contractVersion'], self::SUPPORTED_CONTRACT_VERSIONS, true)) {
                [$status, $reason] = ['incompatible', 'contract_version_unsupported'];
            } else {
                [$status, $reason] = self::gate($d, $appEnabled, $state);
            }
            $result[] = [
                'entry' => [
                    'id' => $d['id'], 'appId' => $d['appId'],
                    'contractVersion' => $d['contractVersion'],
                    'formats' => array_map(static fn(string $f): array => ['id' => $f], $d['formats']),
                    'capabilities' => $d['capabilities'],
                    'legacy' => $d['legacy'], 'status' => $status, 'reason' => $reason,
                    'selectable' => $status === 'available',
                ],
                'source' => $status === 'available' ? $d['source'] : null,
            ];
        }
        usort($result, static fn(array $a, array $b): int =>
            [$a['entry']['id'], $a['entry']['appId']] <=> [$b['entry']['id'], $b['entry']['appId']]);
        return $result;
    }

    /**
     * @param array<string,mixed> $d
     * @param callable(string):bool $appEnabled
     * @param array<string,bool> $state
     * @return array{string,string}
     */
    private static function gate(array $d, callable $appEnabled, array $state): array {
        try {
            $enabled = $appEnabled($d['appId']) === true;
        } catch (\Throwable) {
            $enabled = false;
        }
        if (!$enabled) {
            return ['disabled', 'app_disabled'];
        }
        $required = array_values(array_unique(array_merge([self::CORE_MODULE], $d['capabilities'])));
        foreach ($required as $module) {
            if (!array_key_exists($module, $state)) {
                return ['unauthorized', 'capability_not_authorized'];
            }
        }
        foreach ($required as $module) {
            if ($state[$module] !== true) {
                return ['disabled', 'module_disabled'];
            }
        }
        return ['available', 'ready'];
    }

    /** @return array<string,mixed> Sanitized descriptor; `error` is null when valid */
    private static function describe(mixed $source, int $index): array {
        $bad = static fn(string $error): array => [
            'id' => 'invalid-' . ($index + 1), 'appId' => '', 'contractVersion' => 0,
            'formats' => [], 'capabilities' => [], 'legacy' => false,
            'error' => $error, 'source' => null,
        ];
        if (!$source instanceof ImportSourceInterface) {
            return $bad('invalid_descriptor');
        }
        try {
            $id = $source->sourceId();
            $app = $source->appId();
            $version = $source->contractVersion();
            $formats = $source->formats();
            $capabilities = $source->capabilities();
        } catch (\Throwable) {
            return $bad('invalid_descriptor');
        }
        if (!SourceSystem::valid($id)) {
            return $bad('invalid_source_id');
        }
        if (!is_string($app) || preg_match('/^[a-z][a-z0-9_]{2,40}$/D', $app) !== 1) {
            return ['id' => $id] + $bad('invalid_app_id');
        }
        if (!is_int($version) || $version < 1 || $version > 65535) {
            return ['id' => $id, 'appId' => $app] + $bad('invalid_contract_version');
        }
        $partial = ['id' => $id, 'appId' => $app, 'contractVersion' => $version];
        if (!is_array($formats) || !array_is_list($formats) || $formats === [] || count($formats) > 10) {
            return $partial + $bad('invalid_formats');
        }
        foreach ($formats as $format) {
            if (!is_string($format) || preg_match('/^[a-z][a-z0-9._-]{0,63}$/D', $format) !== 1) {
                return $partial + $bad('invalid_formats');
            }
        }
        if (count(array_unique($formats)) !== count($formats)) {
            return $partial + $bad('invalid_formats');
        }
        if (!is_array($capabilities) || !array_is_list($capabilities) || count($capabilities) > 10) {
            return $partial + $bad('invalid_capabilities');
        }
        foreach ($capabilities as $capability) {
            if (!is_string($capability)
                || preg_match('/^librefinance_[a-z][a-z0-9_]{2,40}$/D', $capability) !== 1) {
                return $partial + $bad('invalid_capabilities');
            }
        }
        if (count(array_unique($capabilities)) !== count($capabilities)) {
            return $partial + $bad('invalid_capabilities');
        }
        return ['id' => $id, 'appId' => $app, 'contractVersion' => $version, 'formats' => $formats,
            'capabilities' => $capabilities, 'legacy' => $source instanceof AkauntingRestExportSource,
            'error' => null, 'source' => $source];
    }
}
