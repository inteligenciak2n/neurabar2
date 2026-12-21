<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class SettingsIndexCardsTest extends TestCase
{
    public function test_settings_cards_stack_vertically_with_section_cards(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Settings/Index.vue');
        $card = file_get_contents(dirname(__DIR__, 3).'/resources/js/Components/SettingsSectionCard.vue');

        $this->assertNotFalse($page);
        $this->assertNotFalse($card);
        $this->assertStringContainsString(':lockable="false"', $page);
        $this->assertStringContainsString('flex flex-col gap-2', $page);
        $this->assertStringContainsString('SettingsSectionCard', $page);
        $this->assertStringContainsString('min-h-[7.5rem]', $card);
        $this->assertStringContainsString('w-48 shrink-0', $card);
        $this->assertStringContainsString('overflow-hidden', $card);
        $this->assertStringNotContainsString('sm:grid-cols-2', $page);
        $this->assertStringContainsString('SettingsSectionHeader', $page);
        preg_match_all("/routeName: '([^']+)'/", $page, $matches);
        $this->assertSame([
            'settings.subscription.index',
            'settings.venue',
            'settings.fiscal.edit',
            'settings.general',
            'settings.kitchen-stations.index',
            'settings.waiter-call-phrases.index',
            'settings.preparation-statuses.index',
            'settings.attendance-channels.index',
            'settings.tabs.index',
            'settings.users.index',
        ], $matches[1]);
        $this->assertStringContainsString('settings.attendance-channels.index', $page);
        $this->assertStringContainsString('settings.tabs.index', $page);
        $this->assertStringContainsString(
            'Choose a section to manage subscription, venue, users, locations and how the operation works.',
            $page,
        );
        $this->assertStringContainsString(
            'Configure the system to best serve your establishment.',
            $page,
        );
        $this->assertStringContainsString('featured: true', $page);
        $this->assertStringContainsString(':featured="section.featured"', $page);
        $this->assertStringContainsString('hover:shadow-gold', $card);
        $this->assertStringContainsString('group-hover:animate-shimmer', $card);
    }

    public function test_portuguese_settings_index_explains_what_can_be_configured(): void
    {
        $translations = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Index.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame('Configurações', $translations['Settings']);
        $this->assertSame(
            'Escolha uma seção para gerenciar assinatura, estabelecimento, usuários, locais e o funcionamento da operação.',
            $translations['Choose a section to manage subscription, venue, users, locations and how the operation works.'],
        );
        $this->assertSame(
            'Configure o sistema para atender o seu estabelecimento da melhor forma.',
            $translations['Configure the system to best serve your establishment.'],
        );
        $this->assertSame('Informações do estabelecimento', $translations['Venue Info']);
        $this->assertSame('Modo de trabalho do estabelecimento', $translations['General']);
        $this->assertSame('Canais de atendimento', $translations['Attendance Channels']);
        $this->assertSame('Frases do chama garçom', $translations['Waiter call phrases']);
        $this->assertSame('Comandas', $translations['Tabs']);
        $this->assertSame(
            'Cadastre os números de comanda compartilhados por todos os canais que exigem comanda.',
            $translations['Register tab numbers shared by every channel that requires a tab.'],
        );
    }
}
