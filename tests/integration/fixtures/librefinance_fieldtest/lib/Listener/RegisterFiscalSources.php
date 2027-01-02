<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceFieldTest\Listener;

use OCA\LibreFinance\PublicAPI\RegisterFiscalDocumentSourcesEvent;
use OCA\LibreFinanceFieldTest\Fiscal\SyntheticSource;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<Event> */
class RegisterFiscalSources implements IEventListener {
    public function handle(Event $event): void {
        if (!$event instanceof RegisterFiscalDocumentSourcesEvent) {
            return;
        }
        $event->register(new SyntheticSource('synthetic-fiscal'));
        $event->register(new SyntheticSource('synthetic-unordered'));
        $event->register(new SyntheticSource('synthetic-failing'));
    }
}
