<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);
/** @var array{quote:?array<string,mixed>,invalid:bool,requesttoken:string} $_ */
/** @var \OCP\IL10N $l */
\OCP\Util::addStyle('librefinance', 'main');
$quote = $_['quote'];
$day = static fn(string $date): string => (string)$l->l('date', new \DateTimeImmutable($date), ['width' => 'medium']);
$money = static function (int $minor) use ($quote, $l): string {
    // Exact digits: no float ever holds an amount.
    $point = $l->getLocaleCode() !== '' && str_starts_with($l->getLocaleCode(), 'en') ? '.' : ',';
    $digits = str_pad((string)abs($minor), $quote['precision'] + 1, '0', STR_PAD_LEFT);
    $whole = $quote['precision'] > 0 ? substr($digits, 0, -$quote['precision']) : $digits;
    $whole = strrev(implode($point === '.' ? ',' : '.', str_split(strrev($whole), 3)));
    return ($minor < 0 ? '-' : '') . ($quote['currency'] === 'BRL' ? 'R$' : $quote['currency']) . ' ' . $whole . ($quote['precision'] > 0 ? $point . substr($digits, -$quote['precision']) : '');
};
?>
<div class="lf-quote">
<?php if ($quote === null): ?>
	<h2><?php p($l->t('This link is not available')); ?></h2>
	<p><?php p($l->t('It may have expired or been replaced. Ask who sent it for a new one.')); ?></p>
<?php else: ?>
	<h2><?php p($l->t('Quote %1$s, version %2$s', [$quote['number'], (string)$quote['version']])); ?></h2>
	<dl>
		<div><dt><?php p($l->t('From')); ?></dt><dd><?php p($quote['issuer']); ?></dd></div>
		<div><dt><?php p($l->t('Customer')); ?></dt><dd><?php p($quote['contactName']); ?></dd></div>
		<div><dt><?php p($l->t('Date')); ?></dt><dd><?php p($day($quote['issueOn'])); ?></dd></div>
		<div><dt><?php p($l->t('Valid until')); ?></dt><dd><?php p($day($quote['validUntil'])); ?></dd></div>
	</dl>
	<div class="lf-quote__scroll"><table>
		<thead><tr><th><?php p($l->t('Description')); ?></th><th class="lf-quote__number"><?php p($l->t('Quantity')); ?></th>
			<th class="lf-quote__number"><?php p($l->t('Unit price')); ?></th><th class="lf-quote__number"><?php p($l->t('Total')); ?></th></tr></thead>
		<tbody>
<?php foreach ($quote['details'] as $line): ?>
			<tr><td><?php p($line['description']); ?></td><td class="lf-quote__number"><?php p((string)$line['quantity']); ?></td>
				<td class="lf-quote__number"><?php p($money($line['unitPriceMinor'])); ?></td><td class="lf-quote__number"><?php p($money($line['totalMinor'])); ?></td></tr>
<?php endforeach; ?>
		</tbody>
	</table></div>
	<dl class="lf-quote__totals">
<?php foreach ([[$l->t('Subtotal before taxes'), 'subtotalMinor'], [$l->t('Taxes'), 'taxMinor'], [$l->t('Withholdings'), 'withheldMinor']] as [$label, $key]): if ($quote[$key] !== 0 && ($quote['taxMinor'] !== 0 || $quote['withheldMinor'] !== 0)): ?>
		<div><dt><?php p($label); ?></dt><dd><?php p($money($quote[$key])); ?></dd></div>
<?php endif; endforeach; ?>
		<div class="lf-quote__total"><dt><?php p($l->t('Total')); ?></dt><dd><?php p($money($quote['totalMinor'])); ?></dd></div>
	</dl>
<?php if ($quote['terms'] !== null): ?>
	<h3><?php p($l->t('Terms')); ?></h3>
	<p class="lf-quote__terms"><?php p($quote['terms']); ?></p>
<?php endif; ?>
	<p class="lf-quote__muted"><?php p($l->t('This is a commercial proposal, not an invoice or a tax document.')); ?></p>
<?php if ($quote['answer'] !== null): ?>
	<p class="lf-quote__answer" role="status"><strong><?php p($quote['answer']['answer'] === 'accepted' ? $l->t('Quote accepted') : $l->t('Quote declined')); ?></strong>
		· <?php p((string)$l->l('datetime', $quote['answer']['answeredAt'])); ?></p>
<?php else: ?>
	<form method="post" class="lf-quote__form">
		<h3><?php p($l->t('Your answer')); ?></h3>
<?php if ($_['invalid']): ?>
		<p role="alert"><?php p($l->t('Your answer was not recorded. Review the fields and try again.')); ?></p>
<?php endif; ?>
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<label for="lf-quote-person"><?php p($l->t('Your name')); ?></label>
		<input id="lf-quote-person" type="text" name="person" maxlength="160" required autocomplete="name">
		<label for="lf-quote-note"><?php p($l->t('Note (optional)')); ?></label>
		<textarea id="lf-quote-note" name="note" maxlength="500" rows="3"></textarea>
		<div class="lf-quote__buttons">
			<button type="submit" name="answer" value="accepted" class="primary"><?php p($l->t('Accept')); ?></button>
			<button type="submit" name="answer" value="declined"><?php p($l->t('Decline')); ?></button>
		</div>
	</form>
<?php endif; ?>
<?php endif; ?>
</div>
