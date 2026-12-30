<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);
\OCP\Util::addScript('librefinance', 'main');
\OCP\Util::addStyle('librefinance', 'main');
?>
<div id="librefinance-app"<?php if ($_['theme'] !== ''): ?> class="lf-themed" data-theme-<?php p($_['theme']); ?>="<?php p($_['theme']); ?>"<?php endif; ?>></div>
