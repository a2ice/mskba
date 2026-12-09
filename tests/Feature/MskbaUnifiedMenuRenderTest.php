<?php

namespace Tests\Feature;

use Tests\TestCase;

final class MskbaUnifiedMenuRenderTest extends TestCase
{
    public function test_unified_menu_renders_account_once_in_correct_order_for_each_account_state(): void
    {
        $items = [
            ['label' => 'Магазин', 'url' => '/shop', 'visible' => true, 'active' => false],
            ['label' => 'Еще', 'url' => null, 'visible' => true, 'active' => false, 'children' => [
                ['label' => 'FAQ', 'url' => '/faq', 'visible' => true, 'active' => false],
            ]],
        ];

        foreach ([
            [true, false, 'Личный кабинет'],
            [true, true, 'Завершить регистрацию'],
            [false, false, 'Войти в аккаунт'],
        ] as [$authenticated, $needsSetup, $label]) {
            foreach ([true, false] as $hasMore) {
                $html = view('navigation.mskba-unified-menu', [
                    'items' => $hasMore ? $items : [$items[0]],
                    'contextItems' => [],
                    'menuAuthenticated' => $authenticated,
                    'menuNeedsPrivacySetup' => $needsSetup,
                    'menuAccountUrl' => '/account',
                    'menuLoginUrl' => '/login',
                    'showAccountConfirmation' => false,
                    'showShare' => false,
                    'helpContext' => 'home',
                ])->render();

                self::assertSame(1, substr_count($html, $label));
                self::assertStringNotContainsString('Сообщения', $html);
                self::assertLessThan(strpos($html, $label), strpos($html, 'Магазин'));
                if ($hasMore) {
                    self::assertStringContainsString('FAQ', $html);
                    self::assertLessThan(strpos($html, 'Еще'), strpos($html, $label));
                }
            }
        }
    }
}
