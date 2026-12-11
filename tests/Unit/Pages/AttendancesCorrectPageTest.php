<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class AttendancesCorrectPageTest extends TestCase
{
    public function test_open_attendances_header_has_correct_attendance_button(): void
    {
        $indexPage = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Attendances/Index.vue');
        $indexPt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Index.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($indexPage);
        $this->assertStringContainsString('data-open-correct', $indexPage);
        $this->assertStringContainsString(":href=\"route('attendances.correct')\"", $indexPage);
        $this->assertStringContainsString("__('Correct attendance')", $indexPage);
        $this->assertSame('Corrigir atendimento', $indexPt['Correct attendance']);
    }

    public function test_correct_page_implements_five_step_guided_wizard(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Attendances/Correct.vue');
        $pt = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Correct.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($page);
        $this->assertStringContainsString("import { useTranslate } from '@/Composables/useTranslate';", $page);
        $this->assertStringContainsString('const __ = useTranslate();', $page);
        $this->assertStringContainsString('data-wizard-progress', $page);
        $this->assertStringContainsString('data-step-active="1"', $page);
        $this->assertStringContainsString('data-step-active="2"', $page);
        $this->assertStringContainsString('data-step-active="3"', $page);
        $this->assertStringContainsString('data-step-active="4"', $page);
        $this->assertStringContainsString('data-step-active="5"', $page);
        $this->assertStringContainsString('data-correct-item-row', $page);
        $this->assertStringContainsString('data-destination-option', $page);
        $this->assertStringContainsString('data-correct-transfer-summary', $page);
        $this->assertStringContainsString('data-correct-confirm', $page);
        $this->assertStringContainsString('data-correct-cancel-exit', $page);
        $this->assertStringContainsString("route('attendances.correct.store')", $page);

        $this->assertSame('Corrigir atendimento', $pt['Correct attendance']);
        $this->assertSame('Encontre a mesa ou comanda', $pt['Find the table or tab']);
        $this->assertSame('Marque o que está errado', $pt['Mark what is wrong']);
        $this->assertSame('O que você quer fazer?', $pt['What do you want to do?']);
        $this->assertSame('Mover para outra comanda', $pt['Move to another tab']);
        $this->assertSame('Mover para outra mesa', $pt['Move to another table']);
        $this->assertSame('Cancelar os itens', $pt['Cancel items']);
        $this->assertSame('Para onde vai?', $pt['Where is it going?']);
        $this->assertSame('Desta mesa', $pt['From this table']);
        $this->assertSame('Livres', $pt['Free']);
        $this->assertSame('Em outras mesas', $pt['At other tables']);
        $this->assertSame('Confira e confirme', $pt['Review and confirm']);
        $this->assertSame('Confirmar mudança', $pt['Confirm change']);
        $this->assertSame('Os pedidos continuam no preparo. Só muda a comanda.', $pt['Orders stay in preparation. Only the tab changes.']);
        $this->assertSame('Cancelar e sair sem mudar nada', $pt['Cancel and exit without changing anything']);
    }
}
