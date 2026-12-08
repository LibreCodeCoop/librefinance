<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCA\LibreFinance\Import\Source\DiscoverySource;

/**
 * Descriptor of a read-only migration source (import source contract v1).
 *
 * A separately installed app registers one descriptor per source through
 * RegisterImportSourcesEvent. Registration is only a declaration:
 * - sourceId: stable, source-neutral ID accepted by SourceSystem::valid(). It
 *   is the same namespace as the historical lfm_records.source_system.
 * - contractVersion: integer in 1..65535; only ImportSourceRegistry::
 *   SUPPORTED_CONTRACT_VERSIONS are selectable, others are incompatible.
 * - appId: the installed Nextcloud app that owns the provider. It must be
 *   enabled for the current user, otherwise the provider is disabled.
 * - formats: list of source format/profile IDs (`[a-z][a-z0-9._-]{0,63}`, at
 *   most 10), for example `akaunting-3.3.2-public-rest-json`.
 * - capabilities: workspace module IDs the provider needs (for example
 *   `librefinance_import`). They must exist and be enabled in the workspace.
 * - createSource(): returns the existing DiscoverySource for an ALREADY
 *   EXPORTED bundle supplied by the operator. It must never open a network
 *   connection, accept a credential or write anything.
 *
 * There is deliberately no field, method or capability that grants destination
 * write authority: core keeps every destination permission, gate and write.
 */
interface ImportSourceInterface {
    public function sourceId(): string;

    public function contractVersion(): int;

    public function appId(): string;

    /** @return list<string> */
    public function formats(): array;

    /** @return list<string> */
    public function capabilities(): array;

    /** Exported bundle text (bounded by core); never a URL, path or credential. */
    public function createSource(string $format, string $bundleJson): DiscoverySource;
}
