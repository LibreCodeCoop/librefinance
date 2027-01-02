// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
document.addEventListener('DOMContentLoaded', () => {
	const notice = document.createElement('aside')
	notice.className = 'lf-demo-notice'
	notice.setAttribute('aria-label', 'Aviso da demonstração')
	const text = document.createElement('p')
	const version = OCP.InitialState.loadState('librefinance_demo', 'version')
	text.textContent = 'Demonstração: dados fictícios, apagados todas as noites. Não digite dados reais, senhas ou documentos. Versão ' + version + '.'
	notice.append(text)
	// Before the page content, so a screen reader finds it first.
	document.body.prepend(notice)
})
