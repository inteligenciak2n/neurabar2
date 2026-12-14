<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class DashboardControlPanelTest extends TestCase
{
    public function test_dashboard_implements_new_control_panel_layout_and_translations(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Dashboard.vue');
        $pt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Dashboard.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($page);
        $this->assertStringContainsString("import { useTranslate } from '@/Composables/useTranslate';", $page);
        $this->assertStringContainsString('const __ = useTranslate();', $page);
        $this->assertStringContainsString('data-system-health-strip', $page);
        $this->assertStringContainsString('data-open-daily-summary', $page);
        $this->assertStringContainsString('data-panel-money-kpis', $page);
        $this->assertStringContainsString('data-kpi-sold-today', $page);
        $this->assertStringContainsString('data-kpi-received-today', $page);
        $this->assertStringContainsString('data-kpi-receivable-today', $page);
        $this->assertStringNotContainsString('data-kpi-comparison', $page);
        $this->assertStringContainsString('data-panel-happening-now', $page);
        $this->assertStringContainsString('data-now-ready-card', $page);
        $this->assertStringContainsString('data-now-waiter-calls-card', $page);
        $this->assertStringContainsString('data-panel-tables-map', $page);
        $this->assertStringContainsString('data-panel-team', $page);
        $this->assertStringContainsString('data-panel-prep-stations', $page);
        $this->assertStringContainsString('data-panel-attention', $page);
        $this->assertStringContainsString('data-panel-sales-by-hour', $page);
        $this->assertStringContainsString("route('attendances.search.nudge-order'", $page);

        $this->assertSame('Painel de controle', $pt['Control Panel']);
        $this->assertSame('Vendido hoje', $pt['Sold today']);
        $this->assertSame('Recebido', $pt['Received']);
        $this->assertSame('A receber', $pt['Receivable']);
        $this->assertSame('O que está acontecendo agora', $pt['What is happening now']);
        $this->assertSame('Prontos sem entregar', $pt['Ready not delivered']);
        $this->assertSame('Chamados de garçom', $pt['Waiter calls']);
        $this->assertSame('Mesas', $pt['Tables']);
        $this->assertSame('Equipe no sistema', $pt['Team in system']);
        $this->assertSame('Setores de preparo', $pt['Prep stations']);
        $this->assertSame('Precisa de atenção', $pt['Needs attention']);
        $this->assertSame('Vendas por hora', $pt['Sales by hour']);
    }
}
