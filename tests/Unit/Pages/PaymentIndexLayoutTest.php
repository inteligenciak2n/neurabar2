<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class PaymentIndexLayoutTest extends TestCase
{
    public function test_payment_page_follows_the_checkout_layout(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Payment/Index.vue');
        $translations = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Index.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($page);
        $this->assertStringContainsString('data-payment-page', $page);
        $this->assertStringContainsString('data-payment-mode', $page);
        $this->assertStringContainsString('data-mode-table', $page);
        $this->assertStringContainsString('data-mode-tab', $page);
        $this->assertStringContainsString('data-tab-list', $page);
        $this->assertStringContainsString('data-close-tab', $page);
        $this->assertStringContainsString("__('Whole table')", $page);
        $this->assertStringContainsString("__('By tab')", $page);
        $this->assertStringContainsString("__('Close tab :tab'", $page);
        $this->assertStringContainsString('data-view-order', $page);
        $this->assertStringContainsString('data-pending-orders', $page);
        $this->assertStringContainsString('data-status-board', $page);
        $this->assertStringContainsString('data-mark-ready', $page);
        $this->assertStringContainsString('data-delete-item', $page);
        $this->assertStringContainsString("__('Ready')", $page);
        $this->assertStringContainsString("__('There are pending orders. Open the order to decide if you can charge.')", $page);
        $this->assertStringContainsString('data-cover-toggle', $page);
        $this->assertStringContainsString('data-service-fee-toggle', $page);
        $this->assertStringContainsString('data-remaining', $page);
        $this->assertStringContainsString('data-table-credit', $page);
        $this->assertStringContainsString('data-use-table-credit', $page);
        $this->assertStringContainsString('data-table-credit-issue', $page);
        $this->assertStringContainsString("__('Use table credit')", $page);
        $this->assertStringContainsString('addMethod', $page);
        $this->assertStringContainsString('data-registered-payments', $page);
        $this->assertStringContainsString('data-add-category', $page);
        $this->assertStringContainsString('data-cover-option-quantities', $page);
        $this->assertStringContainsString("__('Cover / cover charge')", $page);
        $this->assertStringContainsString("__('View order')", $page);
        $this->assertStringContainsString("__('Add category')", $page);
        $this->assertStringContainsString("__('Remaining')", $page);
        $this->assertStringContainsString("__('Registered payments')", $page);
        $this->assertStringContainsString("__('Partial payment registered')", $page);
        $this->assertStringContainsString('isPartial', $page);
        $this->assertStringContainsString('canSubmit', $page);
        $this->assertSame('Couvert / cobertura', $translations['Cover / cover charge']);
        $this->assertSame('Visualizar pedido', $translations['View order']);
        $this->assertSame('Adicionar categoria', $translations['Add category']);
        $this->assertSame('Falta', $translations['Remaining']);
        $this->assertSame('Pagamentos registrados', $translations['Registered payments']);
        $this->assertSame('Pagamento parcial registrado', $translations['Partial payment registered']);
        $this->assertSame('Confirmar pagamento', $translations['Confirm Payment']);
        $this->assertSame('Mesa inteira', $translations['Whole table']);
        $this->assertSame('Por comanda', $translations['By tab']);
        $this->assertSame('Dar baixa na Comanda :tab', $translations['Close tab :tab']);
        $this->assertSame('Selecionada', $translations['Selected']);
        $this->assertSame('Paga', $translations['Paid']);
        $this->assertSame('Crédito da mesa', $translations['Table credit']);
        $this->assertSame('Usar crédito', $translations['Use table credit']);
        $this->assertSame('Adicionar método', $translations['Add method']);
        $this->assertSame('Pronto', $translations['Ready']);
        $this->assertSame(
            'Há pedidos pendentes. Abra o pedido para decidir se pode cobrar.',
            $translations['There are pending orders. Open the order to decide if you can charge.'],
        );
    }
}
