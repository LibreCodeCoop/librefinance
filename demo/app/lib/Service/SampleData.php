<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceDemo\Service;

use DateTimeImmutable;
use OCA\LibreFinance\Domain\Banking\BankingService;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Domain\Obligations\ObligationService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\CatalogService;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\DimensionService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\SpaceService;

/**
 * Example workspaces of the signed-in visitor. Everything is made up, nothing
 * has a tax ID, and dates follow the calendar so the demo never looks abandoned.
 * It uses the services of LibreFinance, so the same rules apply as on the screens.
 */
final class SampleData {
    private int $space = 0;
    private int $entries = 0;
    /** @var array<string, int> */
    private array $accounts = [];

    public function __construct(
        private SpaceService $spaces,
        private LedgerService $ledger,
        private CategoryService $categories,
        private CatalogService $contacts,
        private ObligationService $obligations,
        private InvoiceService $invoices,
        private BankingService $banking,
        private DimensionService $dimensions,
        private BusinessClock $clock,
    ) {
    }

    public function create(): void {
        $this->cooperative();
        $this->personal();
        $this->business();
    }

    private function personal(): void {
        $this->open('Minha casa (exemplo)', 'personal');
        $salary = $this->category('SALARIO', 'Salário', 'income', '#2f7d4f');
        $home = $this->category('MORADIA', 'Moradia', 'expense', '#6a4c93');
        $food = $this->category('MERCADO', 'Mercado', 'expense', '#b3541e');
        $this->entry(-35, 420000, 'Salário', $salary, true);
        $this->entry(-33, 130000, 'Aluguel', $home);
        $this->entry(-20, 48730, 'Compras do mês', $food);
        $this->entry(-5, 420000, 'Salário', $salary, true);
        $this->entry(-4, 61280, 'Compras do mês', $food);
        $this->entry(0, 3890, 'Padaria', $food);
        $this->bill('payable', 'Conta de luz', 18740, 2);
        $this->bill('payable', 'Internet', 9990, 6);
        $this->bill('payable', 'Aluguel', 130000, 9);
    }

    private function business(): void {
        $this->open('Padaria Exemplo', 'organization');
        $sales = $this->category('VENDAS', 'Vendas no balcão', 'income', '#2f7d4f');
        $supplies = $this->category('INSUMOS', 'Ingredientes', 'expense', '#b3541e');
        $rent = $this->category('ALUGUEL', 'Aluguel', 'expense', '#6a4c93');
        foreach ([-34 => 812000, -27 => 774500, -20 => 839900, -13 => 801200, -6 => 867300, 0 => 158400] as $day => $amount) {
            $this->entry($day, $amount, $day === 0 ? 'Vendas do dia' : 'Vendas da semana', $sales, true);
        }
        $this->entry(-33, 298000, 'Farinha e fermento', $supplies);
        $this->entry(-30, 260000, 'Aluguel do mês passado', $rent);
        $this->entry(-5, 204780, 'Embalagens', $supplies);
        $this->entry(0, 42350, 'Frutas', $supplies);
        $school = $this->contact('Escola Exemplo', 'customer');
        $cafe = $this->contact('Café Fictício', 'customer');
        $mill = $this->contact('Moinho Exemplo', 'vendor');
        $this->invoice('DEMO-001', $school, -12, 8, 'Café da manhã para 40 pessoas', 132000, true);
        $this->invoice('DEMO-002', $cafe, -20, -3, 'Pães da semana', 54000, true);
        $this->invoice('DEMO-003', $school, 0, 15, 'Bolo de formatura', 38000, false);
        $this->bill('payable', 'Conta de luz', 48790, 0);
        $this->bill('payable', 'Farinha', 187500, 5, $mill);
        $this->bill('payable', 'Manutenção do forno', 65000, 12);
        $this->banking->import($this->space, $this->accounts['1000'], "id,date,amount,description\n"
            . 'demo-1,' . $this->day(-1) . ",-487.90,Energia Exemplo\n"
            . 'demo-2,' . $this->day(-1) . ",540.00,Pix recebido\n"
            . 'demo-3,' . $this->day(0) . ",-423.50,Hortifruti Exemplo\n");
    }

    private function cooperative(): void {
        $this->open('Cooperativa Exemplo', 'organization');
        $services = $this->category('SERVICOS', 'Serviços prestados', 'income', '#14615e');
        $dues = $this->category('MENSALIDADE', 'Mensalidades', 'income', '#2f7d4f');
        $work = $this->category('PRODUCAO', 'Produção dos membros', 'expense', '#b3541e');
        foreach (['Ana Exemplo', 'Bruno Exemplo', 'Carla Exemplo'] as $member) {
            $this->contact($member . ' (membro)', 'both');
        }
        $projects = (int)$this->dimensions->createDefinition($this->space, 'PROJETO', 'Projeto')['id'];
        $this->dimensions->createValue($this->space, $projects, 'HORTA', 'Horta comunitária');
        $this->dimensions->createValue($this->space, $projects, 'CURSO', 'Curso de software livre');
        $this->entry(-32, 950000, 'Curso de software livre', $services, true);
        $this->entry(-28, 610000, 'Produção do mês passado', $work);
        $this->entry(-8, 720000, 'Feira da horta comunitária', $services, true);
        $this->entry(-3, 15000, 'Mensalidades', $dues, true);
        $this->entry(0, 430000, 'Produção do mês', $work);
        $this->bill('receivable', 'Curso: segunda parcela', 475000, 7);
        $this->bill('payable', 'Aluguel da sala', 90000, 4);
    }

    private function open(string $name, string $kind): void {
        $this->space = (int)$this->spaces->create($name, $kind, 'BRL')['id'];
        $this->accounts = array_map('intval', array_column($this->ledger->accounts($this->space), 'id', 'code'));
        $this->entries = 0;
    }

    private function category(string $code, string $name, string $kind, string $color): int {
        return (int)$this->categories->create($this->space, $code, $name, $kind, null,
            $this->accounts[$kind === 'income' ? '4000' : '5000'], $color)['id'];
    }

    private function contact(string $name, string $kind): int {
        return (int)$this->contacts->createContact($this->space, $name, $kind, null, null)['id'];
    }

    private function entry(int $day, int $amountMinor, string $memo, int $category, bool $income = false): void {
        [$debit, $credit] = $income ? ['1000', '4000'] : ['5000', '1000'];
        $this->ledger->createJournal($this->space, $this->accounts[$debit], $this->accounts[$credit], $amountMinor,
            $this->day($day), $memo, 'demo:sample:' . $this->space . ':' . ++$this->entries, $category);
    }

    private function bill(string $kind, string $description, int $amountMinor, int $due, ?int $contact = null): void {
        $this->obligations->create($this->space, $kind, $description, '', $amountMinor, $this->day(-10), $this->day($due), $contact);
    }

    private function invoice(string $number, int $contact, int $issue, int $due, string $line, int $amountMinor, bool $issued): void {
        $id = (int)$this->invoices->create($this->space, $number, 'invoice', $contact, $this->day($issue), $this->day($due),
            [['description' => $line, 'quantity' => 1, 'unitPriceMinor' => $amountMinor]], 'BR')['id'];
        if ($issued) {
            $this->invoices->issue($this->space, $id);
        }
    }

    private function day(int $offset): string {
        return (new DateTimeImmutable($this->clock->dateOf($this->clock->timestamp(), $this->space)))
            ->modify($offset . ' days')->format('Y-m-d');
    }
}
