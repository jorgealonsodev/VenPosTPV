<?php
/**
 * Copyright (c) VenPosTPV. All rights reserved.
 * See LICENSE for license details.
 */

declare(strict_types=1);

namespace Tests\Unit\Module\TpvConnect;

use PHPUnit\Framework\TestCase;

class ReleaseMetadataTest extends TestCase
{
    public function test_public_module_versions_are_consistent_and_newer_than_0_1_0(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        $php = (string) file_get_contents($moduleRoot . '/tpvconnect.php');
        $xml = (string) file_get_contents($moduleRoot . '/config.xml');

        self::assertSame('0.11.0', $this->declaredPhpVersion($php));
        self::assertSame($this->declaredPhpVersion($php), $this->declaredXmlVersion($xml));
        self::assertTrue(version_compare($this->declaredPhpVersion($php), '0.1.0', '>'));
    }

    public function test_prestashop_9_is_accepted_in_both_declarations(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        $php = (string) file_get_contents($moduleRoot . '/tpvconnect.php');
        $xml = (string) file_get_contents($moduleRoot . '/config.xml');

        preg_match("/'max'\\s*=>\\s*'([^']+)'/", $php, $phpMax);
        preg_match_all('/<max>([^<]+)<\\/max>/', $xml, $xmlMax);

        self::assertTrue(version_compare('9.2.0', $phpMax[1] ?? '', '<='), 'ps_versions_compliancy max in tpvconnect.php');
        self::assertCount(2, $xmlMax[1]);
        foreach ($xmlMax[1] as $max) {
            self::assertTrue(version_compare('9.2.0', $max, '<='), 'max in config.xml');
        }
    }

    public function test_no_module_code_calls_apis_removed_in_prestashop_9(): void
    {
        $offenders = [];
        $moduleRoot = dirname(__DIR__, 2);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($moduleRoot, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/tests/')) {
                continue;
            }
            if (preg_match('/Tools::encrypt\\(/', (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = substr($file->getPathname(), \strlen($moduleRoot) + 1);
            }
        }

        self::assertSame([], $offenders, 'Tools::encrypt() does not exist in PrestaShop 9');
    }

    private function declaredPhpVersion(string $php): string
    {
        preg_match('/[$]this->version\s*=\s*\'([^\']+)\';/', $php, $matches);

        return $matches[1] ?? '';
    }

    private function declaredXmlVersion(string $xml): string
    {
        preg_match('/<version><!\[CDATA\[([^]]+)\]\]><\/version>/', $xml, $matches);

        return $matches[1] ?? '';
    }

    public function test_0_2_0_upgrade_is_a_configuration_preserving_no_op(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \Configuration::$values = [
            'TPVCONNECT_URL' => 'https://tpv.example.test',
            'TPVCONNECT_SSO_SECRET' => 'existing-secret',
            'TPV_OS_PAID' => '42',
        ];
        $before = \Configuration::$values;

        require_once $moduleRoot . '/upgrade/upgrade-0.2.0.php';

        self::assertTrue(function_exists('upgrade_module_0_2_0'));
        self::assertTrue(upgrade_module_0_2_0(new \Module()));
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_3_0_upgrade_is_a_configuration_preserving_no_op(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \Configuration::$values = ['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPV_OS_REFUND' => '43'];
        $before = \Configuration::$values;

        require_once $moduleRoot . '/upgrade/upgrade-0.3.0.php';

        self::assertTrue(upgrade_module_0_3_0(new \Module()));
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_4_0_upgrade_is_a_configuration_preserving_no_op(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \Configuration::$values = ['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPV_OS_REFUND' => '43'];
        $before = \Configuration::$values;

        require_once $moduleRoot . '/upgrade/upgrade-0.4.0.php';

        self::assertTrue(upgrade_module_0_4_0(new \Module()));
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_5_0_upgrade_creates_the_pending_web_refund_state_once_and_keeps_the_rest(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \OrderState::$states = [43 => ['name' => [1 => 'Devolución TPV']], 44 => [], 45 => []];
        \Configuration::$values = ['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPV_OS_PAID' => 44, 'TPV_OS_REFUND' => 43, 'TPV_OS_PENDING_SYNC' => 45];

        require_once $moduleRoot . '/upgrade/upgrade-0.5.0.php';

        self::assertTrue(upgrade_module_0_5_0(new \Module()));
        $pendingId = (int) \Configuration::$values['TPV_OS_REFUND_PENDING'];
        self::assertGreaterThan(45, $pendingId);
        self::assertSame('Devuelto en tienda – reembolso pendiente', \OrderState::$states[$pendingId]['name'][1]);
        self::assertSame(['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPV_OS_PAID' => 44, 'TPV_OS_REFUND' => 43, 'TPV_OS_PENDING_SYNC' => 45], array_diff_key(\Configuration::$values, ['TPV_OS_REFUND_PENDING' => true]));

        // Running it again (or reinstalling) reuses the state instead of adding another.
        $count = \count(\OrderState::$states);
        self::assertTrue(upgrade_module_0_5_0(new \Module()));
        self::assertSame($count, \count(\OrderState::$states));
        self::assertSame($pendingId, (int) \Configuration::$values['TPV_OS_REFUND_PENDING']);
    }

    public function test_0_6_0_upgrade_registers_the_reference_hook_and_keeps_the_configuration(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \Configuration::$values = ['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPV_OS_PAID' => 44];
        $before = \Configuration::$values;
        $module = new \Module();

        require_once $moduleRoot . '/upgrade/upgrade-0.6.0.php';

        self::assertTrue(upgrade_module_0_6_0($module));
        self::assertContains('actionGenerateDocumentReference', $module->registeredHooks);
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_7_0_upgrade_registers_the_free_item_mail_hook_and_completes_the_webservice_key(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \Configuration::$values = ['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPVCONNECT_WS_KEY_ID' => '12'];
        $before = \Configuration::$values;
        \Db::$inserted = [];
        \Db::$permissionRows = [['resource' => 'products', 'method' => 'GET']];
        $module = new \Module();

        require_once $moduleRoot . '/upgrade/upgrade-0.7.0.php';

        self::assertTrue(upgrade_module_0_7_0($module));
        self::assertContains('actionPaymentModuleProductVarTplAfter', $module->registeredHooks);
        self::assertContains('actionGenerateDocumentReference', $module->registeredHooks);
        $granted = array_map(static fn (array $row): string => $row['data']['resource'] . ' ' . $row['data']['method'] . ' ' . $row['data']['id_webservice_account'], \Db::$inserted);
        self::assertContains('cart_rules POST 12', $granted);
        self::assertNotContains('products GET 12', $granted);
        self::assertSame($before, \Configuration::$values);
        \Db::$permissionRows = [];
    }

    public function test_0_8_3_upgrade_changes_nothing_in_the_shop(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        require_once $moduleRoot . '/upgrade/upgrade-0.8.3.php';
        $before = \Configuration::$values;

        self::assertTrue(upgrade_module_0_8_3(new \Module()));
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_8_4_upgrade_changes_nothing_in_the_shop(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        require_once $moduleRoot . '/upgrade/upgrade-0.8.4.php';
        $before = \Configuration::$values;

        self::assertTrue(upgrade_module_0_8_4(new \Module()));
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_9_0_upgrade_creates_the_journal_table_on_a_0_8_4_shop_and_keeps_the_configuration(): void
    {
        $moduleRoot = dirname(__DIR__, 2);
        \Configuration::$values = ['TPVCONNECT_SSO_SECRET' => 'existing-secret', 'TPV_OS_PAID' => 44, 'TPVCONNECT_WS_KEY_ID' => '12'];
        $before = \Configuration::$values;
        \Db::$executed = [];

        require_once $moduleRoot . '/upgrade/upgrade-0.9.0.php';

        self::assertTrue(upgrade_module_0_9_0(new \Module()));
        $created = array_values(array_filter(\Db::$executed, static fn (string $sql): bool => str_contains($sql, 'CREATE TABLE IF NOT EXISTS `ps_tpvconnect_journal`')));
        self::assertCount(1, $created);
        self::assertSame([], array_filter(\Db::$executed, static fn (string $sql): bool => preg_match('/\\b(DROP|DELETE|TRUNCATE|ALTER)\\b/i', $sql) === 1));
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_10_0_upgrade_takes_the_generic_products_out_of_every_category_and_drops_their_old_cart_prices(): void
    {
        $products = ['21.00' => ['id_product' => 30, 'slots' => [1 => 301]], '10.00' => ['id_product' => 31, 'slots' => [1 => 311]]];
        \Configuration::$values = [\FreeItemCatalog::CONFIG_KEY => json_encode($products)];
        $before = \Configuration::$values;
        \Db::$executed = [];

        require_once dirname(__DIR__, 2) . '/upgrade/upgrade-0.10.0.php';

        self::assertTrue(upgrade_module_0_10_0(new \Module()));
        self::assertCount(6, \Db::$executed);
        foreach ([30, 31] as $i => $id) {
            self::assertSame("DELETE FROM `ps_category_product` WHERE id_product = $id", \Db::$executed[3 * $i]);
            self::assertStringContainsString("DELETE FROM `ps_specific_price` WHERE `id_product` = $id AND `id_cart` > 0", \Db::$executed[3 * $i + 2]);
        }
        self::assertSame($before, \Configuration::$values);
    }

    public function test_0_10_0_upgrade_never_fails_because_prestashop_would_turn_the_module_off(): void
    {
        \Configuration::$values = [\FreeItemCatalog::CONFIG_KEY => json_encode(['21.00' => ['id_product' => 30, 'slots' => [1 => 301]]])];
        require_once dirname(__DIR__, 2) . '/upgrade/upgrade-0.10.0.php';

        foreach (['category_product', 'search_index', 'specific_price'] as $table) {
            \PrestaShopLogger::$logs = [];
            \Db::$failingTable = $table;
            try {
                self::assertTrue(upgrade_module_0_10_0(new \Module()), $table);
            } finally {
                \Db::$failingTable = null;
            }
            self::assertCount(1, \PrestaShopLogger::$logs, $table);
            self::assertStringContainsString('30', \PrestaShopLogger::$logs[0]['message']);
        }
    }

    public function test_0_10_0_upgrade_changes_nothing_in_a_shop_without_generic_products(): void
    {
        \Configuration::$values = [];
        \Db::$executed = [];
        require_once dirname(__DIR__, 2) . '/upgrade/upgrade-0.10.0.php';

        self::assertTrue(upgrade_module_0_10_0(new \Module()));
        self::assertSame([], \Db::$executed);
    }

    public function test_changelog_documents_the_current_version(): void
    {
        $changelog = (string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md');

        self::assertStringContainsString("## 0.11.0\n", $changelog);
        self::assertStringContainsString("## 0.10.0\n", $changelog);
        self::assertStringContainsString("## 0.9.0\n", $changelog);
        self::assertStringContainsString("## 0.8.4\n", $changelog);
        self::assertStringContainsString("## 0.8.3\n", $changelog);
        self::assertStringContainsString("## 0.8.0\n", $changelog);
        self::assertStringContainsString("## 0.7.1\n", $changelog);
        self::assertStringContainsString("## 0.7.0\n", $changelog);
        self::assertStringContainsString("## 0.6.2\n", $changelog);
        self::assertStringContainsString("## 0.6.1\n", $changelog);
        self::assertStringContainsString("## 0.6.0\n", $changelog);
    }
}
