<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** @var array $_ */
/** @var \OCP\IL10N $l */
$query = static fn(array $change): string => $_['address'] . '?' . http_build_query(array_filter(
    $change + ['q' => $_['search'], 'kind' => $_['kind']], static fn(mixed $value): bool => $value !== '' && $value !== 1));
$kinds = ['' => $l->t('Products and services'), 'product' => $l->t('Products'), 'service' => $l->t('Services')];
?>
<style>
    #content.app-librefinance { overflow: auto; }
    .lf-catalog { box-sizing: border-box; width: 100%; max-width: 1100px; margin: 0 auto; padding: 24px 16px 48px; color: var(--color-main-text); }
    .lf-catalog__head { display: flex; flex-wrap: wrap; align-items: center; gap: 16px; margin-bottom: 24px; }
    .lf-catalog__head img { max-width: 160px; max-height: 72px; object-fit: contain; }
    .lf-catalog__title { margin: 0; font-size: 28px; font-weight: 700; line-height: 1.2; overflow-wrap: anywhere; }
    .lf-catalog a { color: var(--color-main-text); text-decoration: underline; }
    .lf-catalog a:focus-visible, .lf-catalog input:focus-visible, .lf-catalog select:focus-visible, .lf-catalog button:focus-visible { outline: 2px solid var(--color-main-text); outline-offset: 2px; }
    .lf-catalog__search { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin-bottom: 24px; }
    .lf-catalog__search label { display: block; margin-bottom: 4px; }
    .lf-catalog__search input, .lf-catalog__search select, .lf-catalog__search button { min-height: 44px; margin: 0 !important; }
    .lf-catalog__search select { padding-inline: 12px 36px; background-repeat: no-repeat; background-position: right 10px center; }
    .lf-catalog__search input { width: 260px; max-width: 100%; }
    .lf-catalog__items { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 240px), 1fr)); gap: 16px; margin: 0; padding: 0; list-style: none; }
    .lf-catalog__items li { display: flex; flex-direction: column; gap: 8px; padding: 16px; border: 1px solid var(--color-border-dark); border-radius: 12px; overflow-wrap: anywhere; }
    .lf-catalog__items img { width: 100%; height: 180px; object-fit: contain; }
    .lf-catalog__items h2 { margin: 0; font-size: 18px; line-height: 1.3; }
    .lf-catalog__items p { margin: 0; }
    .lf-catalog__kind { font-size: 14px; }
    .lf-catalog__text { white-space: pre-line; }
    .lf-catalog__price { margin-top: auto !important; font-weight: 700; }
    .lf-catalog__pages { display: flex; gap: 24px; margin-top: 24px; }
    .lf-catalog__pages a { display: inline-block; min-height: 24px; padding: 10px 0; }
    .lf-catalog__preview { margin: 0 0 24px; padding: 12px 16px; border: 2px solid var(--color-main-text); border-radius: 8px; }
</style>
<main id="app-content" class="lf-catalog">
    <?php if ($_['preview']) { ?>
        <p class="lf-catalog__preview" role="note"><?php p($l->t('Preview: only managers of this workspace see this page.')); ?></p>
    <?php } ?>
    <div class="lf-catalog__head">
        <?php if ($_['logo'] !== null) { ?><img src="<?php p($_['logo']); ?>" alt=""><?php } ?>
        <div>
            <?php // The page layout already has the title as its hidden main heading. ?>
            <p class="lf-catalog__title" aria-hidden="true"><?php p($_['title']); ?></p>
            <?php if ($_['contact'] !== null) { ?>
                <p><?php p($l->t('Contact:')); ?> <a href="<?php p($_['contact']['link']); ?>" rel="noopener noreferrer nofollow"><?php p($_['contact']['label']); ?></a></p>
            <?php } ?>
        </div>
    </div>
    <form class="lf-catalog__search" method="get" action="<?php p($_['address']); ?>" role="search">
        <div>
            <label for="lf-catalog-q"><?php p($l->t('Search by name or description')); ?></label>
            <input id="lf-catalog-q" type="search" name="q" maxlength="80" value="<?php p($_['search']); ?>">
        </div>
        <div>
            <label for="lf-catalog-kind"><?php p($l->t('Show')); ?></label>
            <select id="lf-catalog-kind" name="kind">
                <?php foreach ($kinds as $value => $label) { ?>
                    <option value="<?php p($value); ?>"<?php if ($value === $_['kind']) { ?> selected<?php } ?>><?php p($label); ?></option>
                <?php } ?>
            </select>
        </div>
        <button type="submit"><?php p($l->t('Search')); ?></button>
    </form>
    <?php if ($_['items'] === []) { ?>
        <p role="status"><?php p($_['search'] === '' && $_['kind'] === '' ? $l->t('Nothing is published here yet.') : $l->t('Nothing was found.')); ?></p>
    <?php } else { ?>
        <ul class="lf-catalog__items">
            <?php foreach ($_['items'] as $item) { ?>
                <li>
                    <?php if ($item['image'] !== null) { ?><img src="<?php p($item['image']); ?>" alt="" loading="lazy"><?php } ?>
                    <h2><?php p($item['name']); ?></h2>
                    <p class="lf-catalog__kind"><?php p($item['kind'] === 'service' ? $l->t('Service') : $l->t('Product')); ?></p>
                    <?php if ($item['description'] !== '') { ?><p class="lf-catalog__text"><?php p($item['description']); ?></p><?php } ?>
                    <?php if ($item['price'] !== null) { ?>
                        <p class="lf-catalog__price"><?php p($item['unit'] === '' ? $item['price'] : $l->t('%1$s per %2$s', [$item['price'], $item['unit']])); ?></p>
                    <?php } elseif ($item['unit'] !== '') { ?>
                        <p class="lf-catalog__price"><?php p($l->t('Unit: %s', [$item['unit']])); ?></p>
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>
    <?php } ?>
    <?php if ($_['number'] > 1 || $_['more']) { ?>
        <nav class="lf-catalog__pages" aria-label="<?php p($l->t('Pages')); ?>">
            <?php if ($_['number'] > 1) { ?><a href="<?php p($query(['page' => $_['number'] - 1])); ?>" rel="prev"><?php p($l->t('Previous page')); ?></a><?php } ?>
            <?php if ($_['more']) { ?><a href="<?php p($query(['page' => $_['number'] + 1])); ?>" rel="next"><?php p($l->t('Next page')); ?></a><?php } ?>
        </nav>
    <?php } ?>
</main>
