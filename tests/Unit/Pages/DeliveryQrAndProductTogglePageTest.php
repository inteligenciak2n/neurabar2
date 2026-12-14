<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class DeliveryQrAndProductTogglePageTest extends TestCase
{
    public function test_delivery_index_page_renders_qr_code_preview_and_download_actions(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Delivery/Index.vue');

        $this->assertNotFalse($page);
        $this->assertStringContainsString('data-delivery-qr-card', $page);
        $this->assertStringContainsString('data-delivery-qr-preview', $page);
        $this->assertStringContainsString("route('delivery.qr-svg')", $page);
        $this->assertStringContainsString("route('delivery.qr-png', { download: 1 })", $page);
        $this->assertStringContainsString("route('delivery.qr-svg', { download: 1 })", $page);
        $this->assertStringContainsString("route('delivery.qr-pdf')", $page);
        $this->assertStringContainsString("__('Delivery QR Code & Ordering Link')", $page);
        $this->assertStringContainsString("__('Open delivery menu')", $page);
    }

    public function test_products_page_has_delivery_toggle_and_upsell_modal_for_venues_without_delivery(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Menu/Products.vue');

        $this->assertNotFalse($page);
        $this->assertStringContainsString('data-product-delivery-toggle', $page);
        $this->assertStringContainsString('data-product-form-delivery-toggle', $page);
        $this->assertStringContainsString('data-delivery-upsell-modal', $page);
        $this->assertStringContainsString('isDeliveryModuleActive', $page);
        $this->assertStringContainsString('bg-gray-300 focus:ring-gray-300 dark:bg-gray-700', $page);
        $this->assertStringContainsString("route('menu.products.toggle-delivery', product.id)", $page);
        $this->assertStringContainsString("route('settings.subscription.index', { module: 'delivery' })", $page);
        $this->assertStringContainsString("__('Available for delivery')", $page);
        $this->assertStringContainsString("__('Unavailable for delivery')", $page);
        $this->assertStringContainsString("__('This option is for venues that also choose to subscribe to the Delivery module.')", $page);
    }

    public function test_portuguese_translations_cover_delivery_toggle_and_qr_code(): void
    {
        $productsPt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Products.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $indexPt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Index.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame('Cardápio cliente local', $productsPt['Local customer menu']);
        $this->assertSame('Ativo para clientes locais', $productsPt['Active for local customers']);
        $this->assertSame('Status atual: desativado para clientes locais', $productsPt['Current status: disabled for local customers']);
        $this->assertSame('Disponível para delivery', $productsPt['Available for delivery']);
        $this->assertSame('Indisponível para delivery', $productsPt['Unavailable for delivery']);
        $this->assertSame(
            'Essa opção é para quem optar por assinar a parte do delivery também.',
            $productsPt['This option is for venues that also choose to subscribe to the Delivery module.'],
        );
        $this->assertSame('QR Code e Link do Delivery', $indexPt['Delivery QR Code & Ordering Link']);
        $this->assertSame('Baixar PNG', $indexPt['Download PNG']);
        $this->assertSame('Imprimir / PDF', $indexPt['Print / PDF']);
    }
}
