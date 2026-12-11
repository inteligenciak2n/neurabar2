<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class AttendancesSearchPageTest extends TestCase
{
    public function test_open_attendances_header_has_search_button_linking_to_search_screen(): void
    {
        $indexPage = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Attendances/Index.vue');
        $indexPt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Index.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($indexPage);
        $this->assertStringContainsString('data-open-search', $indexPage);
        $this->assertStringContainsString(":href=\"route('attendances.search')\"", $indexPage);
        $this->assertStringNotContainsString('@click="openLocator"', $indexPage);
        $this->assertStringContainsString('size="md"', $indexPage);
        $this->assertStringContainsString('searchButtonLabel', $indexPage);
        $this->assertStringContainsString("__('Search orders, tabs and tables')", $indexPage);
        $this->assertStringContainsString("__('Search orders and tabs')", $indexPage);
        $this->assertStringContainsString("__('Search orders and tables')", $indexPage);
        $this->assertStringContainsString("__('Search orders')", $indexPage);
        $this->assertSame('Buscar pedidos, comandas e mesas', $indexPt['Search orders, tabs and tables']);
        $this->assertSame('Buscar pedidos e comandas', $indexPt['Search orders and tabs']);
        $this->assertSame('Buscar pedidos e mesas', $indexPt['Search orders and tables']);
        $this->assertSame('Buscar pedidos', $indexPt['Search orders']);
    }

    public function test_search_page_implements_tab_table_and_order_views_matching_design(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Attendances/Search.vue');
        $pt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Search.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($page);
        $this->assertStringContainsString("import { useTranslate } from '@/Composables/useTranslate';", $page);
        $this->assertStringContainsString('const __ = useTranslate();', $page);
        $this->assertStringContainsString('visibleTabs', $page);
        $this->assertStringContainsString('visibleOrderSearchModes', $page);
        $this->assertStringContainsString(':data-search-tab="tab.key"', $page);

        // Tab search actions & states
        $this->assertStringContainsString('data-tab-result-open', $page);
        $this->assertStringContainsString('data-tab-result-free', $page);
        $this->assertStringContainsString('data-tab-result-not-found', $page);
        $this->assertStringContainsString('data-tab-other-results', $page);
        $this->assertStringContainsString('data-tab-action-place-order', $page);
        $this->assertStringContainsString('data-tab-action-view-items', $page);
        $this->assertStringContainsString('data-tab-action-change-table', $page);
        $this->assertStringContainsString('data-tab-action-payment', $page);
        $this->assertStringContainsString('data-tab-action-open-at-table', $page);

        // Table search actions & states
        $this->assertStringContainsString('data-table-result-occupied', $page);
        $this->assertStringContainsString('data-table-result-free', $page);
        $this->assertStringContainsString('data-table-tab-row', $page);
        $this->assertStringContainsString('data-table-action-place-order', $page);
        $this->assertStringContainsString('data-table-action-new-tab', $page);
        $this->assertStringContainsString('data-table-action-view-order', $page);
        $this->assertStringContainsString('data-table-action-payment', $page);
        $this->assertStringContainsString('data-table-action-open', $page);

        // Order search filters, 4-step bar & actions
        $this->assertStringContainsString(':data-order-by="mode.key"', $page);
        $this->assertStringContainsString('data-order-status-filters', $page);
        $this->assertStringContainsString('data-order-progress', $page);
        $this->assertStringContainsString('data-order-action-deliver', $page);
        $this->assertStringContainsString('data-order-action-nudge', $page);

        // Portuguese labels
        $this->assertSame('Buscar', $pt['Search']);
        $this->assertSame('Comanda', $pt['Tab']);
        $this->assertSame('Mesa', $pt['Table']);
        $this->assertSame('Pedido', $pt['Order']);
        $this->assertSame('Lançar pedido', $pt['Place order']);
        $this->assertSame('Ver itens', $pt['View items']);
        $this->assertSame('Trocar de mesa', $pt['Change table']);
        $this->assertSame('Pagamento', $pt['Payment']);
        $this->assertSame('Abrir em uma mesa', $pt['Open at a table']);
        $this->assertSame('Comanda não encontrada', $pt['Tab not found']);
        $this->assertSame('Mesa livre', $pt['Free table']);
        $this->assertSame('Abrir mesa', $pt['Open table']);
        $this->assertSame('Localizar pedido por:', $pt['Find order by:']);
        $this->assertSame('Não entregues', $pt['Not delivered']);
        $this->assertSame('Levar à mesa · marcar entregue', $pt['Take to table · mark delivered']);
        $this->assertSame('Cobrar a cozinha', $pt['Nudge kitchen']);
        $this->assertSame('Pronto', $pt['Ready']);
        $this->assertSame('Prontos', $pt['Ready orders']);
    }
}
