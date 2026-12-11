<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class DailySummaryPageTest extends TestCase
{
    public function test_dashboard_has_daily_summary_button(): void
    {
        $dashboard = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Dashboard.vue');
        $dashboardPt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Dashboard.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($dashboard);
        $this->assertStringContainsString('data-open-daily-summary', $dashboard);
        $this->assertStringContainsString(":href=\"route('dashboard.daily-summary')\"", $dashboard);
        $this->assertStringContainsString("__('Daily Summary')", $dashboard);
        $this->assertSame('Resumo do dia', $dashboardPt['Daily Summary']);
    }

    public function test_daily_summary_page_contains_all_report_sections_and_paywall(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Dashboard/DailySummary.vue');
        $pt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/DailySummary.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($page);
        $this->assertStringContainsString("import { useTranslate } from '@/Composables/useTranslate';", $page);
        $this->assertStringContainsString('const __ = useTranslate();', $page);
        $this->assertStringContainsString('data-daily-prev-day', $page);
        $this->assertStringContainsString('data-daily-choose-date', $page);
        $this->assertStringContainsString('data-daily-print', $page);
        $this->assertStringContainsString('data-daily-summary-locked', $page);
        $this->assertStringContainsString('data-daily-upgrade-cta', $page);
        $this->assertStringContainsString("route('settings.subscription.index', { module: 'financial_dashboard' })", $page);
        $this->assertStringContainsString('data-daily-kpis', $page);
        $this->assertStringContainsString('data-daily-reconciliation', $page);
        $this->assertStringContainsString('data-daily-sales-by-category', $page);
        $this->assertStringContainsString('data-daily-payment-methods', $page);
        $this->assertStringContainsString('data-daily-items-sold', $page);
        $this->assertStringContainsString('data-daily-cancelled', $page);
        $this->assertStringContainsString('data-daily-discounts', $page);
        $this->assertStringContainsString('data-daily-audit-changes', $page);

        $this->assertSame('Resumo do dia', $pt['Daily Summary']);
        $this->assertSame('Dia anterior', $pt['Previous day']);
        $this->assertSame('Escolher data', $pt['Choose date']);
        $this->assertSame('Imprimir / PDF', $pt['Print / PDF']);
        $this->assertSame('Conferência: bateu', $pt['Reconciliation: matched']);
        $this->assertSame('Vendas por categoria', $pt['Sales by category']);
        $this->assertSame('Formas de pagamento', $pt['Payment methods']);
        $this->assertSame('Itens vendidos', $pt['Items sold']);
        $this->assertSame('Pedidos cancelados', $pt['Cancelled orders']);
        $this->assertSame('Descontos realizados', $pt['Discounts applied']);
        $this->assertSame('Trocas de comanda, mesa e pedido', $pt['Tab, table and order changes']);
        $this->assertSame('Pegar plano pago', $pt['Upgrade to a paid plan']);

        $subscriptionPage = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Settings/Subscription/Index.vue');
        $this->assertNotFalse($subscriptionPage);
        $this->assertStringContainsString('scrollToRequestedModule', $subscriptionPage);
        $this->assertStringContainsString('module-card-${venue.id}-${module.code}', $subscriptionPage);
        $this->assertStringContainsString(':data-module-card="module.code"', $subscriptionPage);
    }
}
