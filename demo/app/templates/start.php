<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** @var array{problem: string, version: string, action: string, requesttoken: string} $_ */
\OCP\Util::addStyle('librefinance_demo', 'start');
?>
<main class="guest-box lf-demo">
	<h2>Conheça o LibreFinance</h2>
	<p><strong>Demonstração.</strong> Os dados são fictícios e tudo é apagado todas as noites. Não digite dados reais, senhas ou documentos.</p>
<?php if ($_['problem'] === 'full') { ?>
	<p role="alert"><strong>Há muitas visitas agora.</strong> Tente de novo mais tarde.</p>
<?php } else {
	if ($_['problem'] === 'failed') { ?>
	<p role="alert"><strong>Não foi possível começar.</strong> Tente de novo em alguns minutos.</p>
<?php } ?>
	<form method="post" action="<?php p($_['action']); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken']); ?>">
		<button type="submit" class="primary">Começar</button>
	</form>
<?php } ?>
	<p>Você recebe uma conta temporária, sem cadastro, com três exemplos. Ela termina em duas horas.</p>
	<p>O servidor guarda por pouco tempo o endereço de rede de quem visita, para evitar abuso.</p>
	<p lang="en"><strong>Demo.</strong> The data is made up and everything is erased every night. Do not enter real data, passwords or documents.</p>
	<p>Versão <?php p($_['version']); ?></p>
</main>
