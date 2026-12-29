<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceFieldTest\Listener;

use OCA\LibreFinance\PublicAPI\ModuleFieldDescriptor;
use OCA\LibreFinance\PublicAPI\RegisterModuleFieldsEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<Event> */
class RegisterFields implements IEventListener {
    public function handle(Event $event): void {
        if (!$event instanceof RegisterModuleFieldsEvent) {
            return;
        }
        $app = 'librefinance_fieldtest';
        $section = 'Field test';
        $event->register(new ModuleFieldDescriptor($app, 'default_sector', ['contact'], 'contact', 'Default sector',
            help: 'New bills of this supplier start with this sector.', sectionLabel: $section));
        $event->register(new ModuleFieldDescriptor($app, 'sector', ['bill', 'bill_line', 'journal'], 'contact', 'Sector',
            help: 'Who the cost belongs to.', sectionLabel: $section, appliesTo: ['journal' => 'outflow'],
            defaultFrom: ['entity' => 'contact', 'key' => 'default_sector']));
        $event->register(new ModuleFieldDescriptor($app, 'tier', ['bill'], 'select', 'Tier',
            sectionLabel: $section, options: ['Gold', 'Silver'], sortOrder: 1));
        // Declared here, handled by another module: that module reads and writes it through FinanceApi.
        $event->register(new ModuleFieldDescriptor($app, 'note', ['contact'], 'text', 'Note',
            sectionLabel: $section, sortOrder: 2, moduleId: 'librefinance_reports'));
    }
}
