<?php
/** Completion hardening: category safety, finite currency/campaign input, CSV neutralization, settings UI. */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$suffix = wp_generate_password(6, false);
$productIds = [];
$termIds = [];
$oldOption = get_option('osh_delete_data_on_uninstall', null);
$source = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');

try {
    $productA = osh_make_product(['name' => 'OSH Completion A ' . $suffix, 'regular_price' => 100000, 'stock' => 4]);
    $productB = osh_make_product(['name' => 'OSH Completion B ' . $suffix, 'regular_price' => 200000, 'stock' => 4]);
    $productIds[] = $productA->get_id();
    $productIds[] = $productB->get_id();
    $aId = $productA->get_id();
    $bId = $productB->get_id();
    $term = wp_insert_term('OSH Completion Cat ' . $suffix, 'product_cat');
    $termId = is_wp_error($term) ? 0 : (int) $term['term_id'];
    if ($termId) {
        $termIds[] = $termId;
        wp_set_object_terms($aId, [$termId], 'product_cat');
    }
    $nonProductTerm = wp_insert_term('OSH Completion Blog Cat ' . $suffix, 'category');
    $nonProductTermId = is_wp_error($nonProductTerm) ? 0 : (int) $nonProductTerm['term_id'];
    if ($nonProductTermId) {
        $termIds[] = $nonProductTermId;
    }

    // 1. Invalid category never silently falls back to the whole catalog.
    $zeroCheck = OSH_Plugin::validatePriceCategory(0);
    osh_check('price category 0 means all products', !empty($zeroCheck['ok']) && $zeroCheck['slug'] === '', $zeroCheck);
    $validCheck = OSH_Plugin::validatePriceCategory($termId);
    $validTerm = get_term($termId, 'product_cat');
    osh_check('price category validates an existing product_cat term', !empty($validCheck['ok']) && $validTerm && !is_wp_error($validTerm) && $validCheck['slug'] === $validTerm->slug, $validCheck);
    $missingCheck = OSH_Plugin::validatePriceCategory(99999999);
    osh_check('nonexistent price category is rejected', empty($missingCheck['ok']) && $missingCheck['error'] !== '', $missingCheck);
    $negativeCheck = OSH_Plugin::validatePriceCategory(-5);
    osh_check('negative price category is rejected', empty($negativeCheck['ok']), $negativeCheck);
    if ($nonProductTermId) {
        $wrongTaxCheck = OSH_Plugin::validatePriceCategory($nonProductTermId);
        osh_check('non product_cat term is rejected as a price category', empty($wrongTaxCheck['ok']), $wrongTaxCheck);
    }

    $preview = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => 10, 'round' => 1, 'category' => $termId, 'dryRun' => true]);
    $previewIds = array_values(array_unique(array_map(static fn ($row) => (int) $row['id'], $preview['rows'] ?? [])));
    osh_check('valid price category filters to products in that product_cat', !empty($preview['rows']) && $previewIds === [$aId], $previewIds);

    $invalidPreview = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => 10, 'round' => 1, 'category' => 99999999, 'dryRun' => true]);
    osh_check('invalid price category preview returns an explicit error and no catalog rows', empty($invalidPreview['rows']) && !empty($invalidPreview['error']), $invalidPreview);
    $invalidApply = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => 10, 'round' => 1, 'category' => 99999999, 'dryRun' => false]);
    osh_check('invalid price category apply creates no batch and returns an error', ($invalidApply['batchId'] ?? '') === '' && (int) ($invalidApply['queued'] ?? 0) === 0 && !empty($invalidApply['error']), $invalidApply);
    $invalidAmountBatch = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => '1e400', 'round' => 1, 'category' => 0, 'productIds' => [$aId], 'dryRun' => true]);
    osh_check('applyPriceBatch directly rejects non-finite amounts without rows', empty($invalidAmountBatch['rows']) && !empty($invalidAmountBatch['error']), $invalidAmountBatch);
    $invalidSelected = OSH_Plugin::applyPriceBatch(['mode' => 'percent', 'amount' => 10, 'round' => 1, 'category' => 99999999, 'productIds' => [$aId], 'dryRun' => true]);
    osh_check('invalid price category is rejected even when products are explicitly listed', empty($invalidSelected['rows']) && !empty($invalidSelected['error']), $invalidSelected);

    $collectMethod = new ReflectionMethod(OSH_Plugin::class, 'collectPriceTargets');
    $collectMethod->setAccessible(true);
    $invalidTargets = $collectMethod->invoke(null, 99999999, []);
    $invalidSelectedTargets = $collectMethod->invoke(null, 99999999, [$aId]);
    osh_check('collectPriceTargets never falls back to all products for an invalid category', $invalidTargets === [] && $invalidSelectedTargets === [], [$invalidTargets, $invalidSelectedTargets]);
    $validTargets = $collectMethod->invoke(null, $termId, []);
    $validTargetIds = array_values(array_unique(array_map(static fn ($target) => (int) $target[1], $validTargets)));
    osh_check('collectPriceTargets returns only the valid category products', $validTargetIds === [$aId], $validTargetIds);

    $applyPricingBody = osh_method_body($source, 'applyPricing') ?? '';
    $groupCurrencyBody = osh_method_body($source, 'groupCurrency') ?? '';
    $convertBody = osh_method_body($source, 'convertCurrency') ?? '';
    osh_check('currency handlers validate rates before storing options', str_contains($applyPricingBody, 'validatePriceCategory') && strpos($groupCurrencyBody, 'parseCurrencyRates') !== false && strpos($convertBody, 'parseCurrencyRates') !== false && strpos($convertBody, 'update_option') > strpos($convertBody, 'parseCurrencyRates') && strpos($groupCurrencyBody, 'update_option') > strpos($groupCurrencyBody, 'parseCurrencyRates'), '');

    // 2. Currency rates and margin must be finite numeric values.
    $defaults = OSH_Plugin::parseCurrencyRates([]);
    osh_check('missing currency rates use finite defaults', !empty($defaults['ok']) && $defaults['rates']['USD'] === 60000.0 && $defaults['rates']['EUR'] === 65000.0 && $defaults['rates']['AED'] === 16000.0 && $defaults['rates']['IRT'] === 1.0 && $defaults['rates']['IRR'] === 0.1, $defaults);
    $validRates = OSH_Plugin::parseCurrencyRates(['rate_usd' => '70000.5', 'rate_eur' => '80000', 'rate_aed' => '20000']);
    osh_check('valid currency rates parse as finite floats', !empty($validRates['ok']) && $validRates['rates']['USD'] === 70000.5 && $validRates['rates']['EUR'] === 80000.0 && $validRates['rates']['AED'] === 20000.0, $validRates);
    $badRateInputs = [
        'non numeric' => ['rate_usd' => 'abc'],
        'overflow INF' => ['rate_usd' => '1e400'],
        'zero' => ['rate_eur' => '0'],
        'negative' => ['rate_aed' => '-5'],
        'empty' => ['rate_usd' => ''],
        'INF token' => ['rate_eur' => 'INF'],
        'too large' => ['rate_usd' => '1e13'],
        'array' => ['rate_usd' => ['1']],
    ];
    $badRateResults = [];
    foreach ($badRateInputs as $label => $input) {
        $parsed = OSH_Plugin::parseCurrencyRates($input);
        $badRateResults[$label] = !empty($parsed['ok']);
    }
    osh_check('non-finite, non-numeric, non-positive and oversized currency rates are rejected', !in_array(true, $badRateResults, true), $badRateResults);
    $finiteChecks = [
        'spaces' => OSH_Plugin::parseFiniteNumber(' 12.5 ') === 12.5,
        'zero' => OSH_Plugin::parseFiniteNumber('0') === 0.0,
        'overflow' => OSH_Plugin::parseFiniteNumber('1e400') === null,
        'INF float' => OSH_Plugin::parseFiniteNumber(INF) === null,
        'NAN float' => OSH_Plugin::parseFiniteNumber(NAN) === null,
        'non numeric' => OSH_Plugin::parseFiniteNumber('abc') === null,
        'empty' => OSH_Plugin::parseFiniteNumber('') === null,
        'array' => OSH_Plugin::parseFiniteNumber(['1']) === null,
    ];
    osh_check('finite number parser rejects overflow, non-finite, non-numeric and non-scalar inputs', !in_array(false, $finiteChecks, true), $finiteChecks);
    osh_check('handlers reject non-finite margin via the finite number parser before applying a currency group preview', str_contains($groupCurrencyBody, "parseFiniteNumber(\$_POST['margin']") && str_contains($groupCurrencyBody, 'marginValue === null'), $groupCurrencyBody);

    // 3. CSV formula neutralization handles leading whitespace/control bypasses.
    $csvCases = [
        '=SUM(A1)' => "'=SUM(A1)",
        '+1+2' => "'+1+2",
        '-2+3' => "'-2+3",
        '@cmd' => "'@cmd",
        "\t=1" => "'\t=1",
        "\r@cmd" => "'\r@cmd",
        "\n=1" => "'\n=1",
        ' =SUM(A1)' => "' =SUM(A1)",
        "  \t+1+2" => "'  \t+1+2",
        ' -2+3' => "' -2+3",
        "\0@x" => "'\0@x",
        "\x01=1" => "'\x01=1",
        "\xC2\xA0=1" => "'\xC2\xA0=1",
        '   hello' => '   hello',
        'normal-value' => 'normal-value',
        '123' => '123',
        '' => '',
    ];
    $csvFailures = [];
    foreach ($csvCases as $raw => $expected) {
        $actual = OSH_Plugin::csvSafeCell($raw);
        if ($actual !== $expected) {
            $csvFailures[$raw] = $actual;
        }
    }
    osh_check('CSV cells neutralize formula prefixes after leading whitespace/control while preserving normal values', $csvFailures === [], $csvFailures);

    // 4. Campaign validation rejects non-finite amounts and malformed variation selections.
    $baseCampaign = [
        'name' => 'OSH Completion Campaign ' . $suffix,
        'start_at' => wp_date('Y-m-d H:i:s', time() - 3600),
        'end_at' => wp_date('Y-m-d H:i:s', time() + 3600),
        'type' => 'percent',
        'amount' => 10,
        'channels' => 'telegram',
    ];
    $validCampaign = OSH_Campaigns::validate($baseCampaign);
    osh_check('base campaign data validates', !empty($validCampaign['ok']), $validCampaign);
    $campaignBadAmounts = ['INF' => INF, 'NAN' => NAN, 'zero' => 0, 'negative' => -5, 'percent over 95' => 96];
    $campaignAmountResults = [];
    foreach ($campaignBadAmounts as $label => $amount) {
        $candidate = $baseCampaign;
        $candidate['amount'] = $amount;
        $result = OSH_Campaigns::validate($candidate);
        $campaignAmountResults[$label] = !empty($result['ok']);
    }
    osh_check('campaign validation rejects non-finite, non-positive and over-limit discounts', !in_array(true, $campaignAmountResults, true), $campaignAmountResults);

    $variable = osh_make_variable_product([3, 4]);
    $productIds[] = $variable->get_id();
    $children = array_map('intval', $variable->get_children());
    $parentId = (int) $variable->get_id();
    $variationId = $children[0] ?? 0;
    $validPair = OSH_Plugin::parseCampaignVariations([$parentId . ':' . $variationId]);
    osh_check('valid parent:variation pair parses', !empty($validPair['ok']) && $validPair['pairs'] === [[$parentId, $variationId]], $validPair);
    osh_check('empty variation input is allowed', OSH_Plugin::parseCampaignVariations([]) === ['ok' => true, 'pairs' => [], 'error' => ''] && OSH_Plugin::parseCampaignVariations(null) === ['ok' => true, 'pairs' => [], 'error' => '']);
    $badVariations = [
        'scalar input' => '12:34',
        'missing pair separator' => [$parentId],
        'too many parts' => [$parentId . ':' . $variationId . ':1'],
        'non numeric' => ['abc:def'],
        'zero ids' => ['0:0'],
        'nested array' => [[$parentId . ':' . $variationId]],
        'foreign variation' => ['99999999:99999999'],
        'swapped ids' => [$variationId . ':' . $parentId],
        'nonexistent variation' => [$parentId . ':99999999'],
    ];
    $variationResults = [];
    foreach ($badVariations as $label => $input) {
        $parsed = OSH_Plugin::parseCampaignVariations($input);
        $variationResults[$label] = !empty($parsed['ok']) || $parsed['pairs'] !== [];
    }
    osh_check('malformed or foreign variation selections are rejected without pairs', !in_array(true, $variationResults, true), $variationResults);
    $saveCampaignBody = osh_method_body($source, 'saveCampaign') ?? '';
    osh_check('campaign save verifies existing edited row, category validity and database writes', str_contains($saveCampaignBody, 'if (!$existing)') && str_contains($saveCampaignBody, 'validatePriceCategory') && str_contains($saveCampaignBody, '=== false') && str_contains($saveCampaignBody, 'parseCampaignVariations'), '');

    // 5. Uninstall opt-in settings are reachable from the dashboard UI.
    update_option('osh_delete_data_on_uninstall', 'no', false);
    ob_start();
    OSH_Plugin::pageDashboard();
    $dashboardNo = (string) ob_get_clean();
    osh_check('dashboard renders the general settings uninstall opt-in form', str_contains($dashboardNo, 'value="osh_save_general"') && str_contains($dashboardNo, 'name="osh_nonce"') && preg_match('/<input[^>]*name="delete_data"[^>]*>/', $dashboardNo, $deleteInputNo) === 1, mb_substr($dashboardNo, 0, 200));
    osh_check('uninstall opt-in checkbox is unchecked by default', !str_contains($deleteInputNo[0] ?? '', 'checked'));
    update_option('osh_delete_data_on_uninstall', 'yes', false);
    ob_start();
    OSH_Plugin::pageDashboard();
    $dashboardYes = (string) ob_get_clean();
    preg_match('/<input[^>]*name="delete_data"[^>]*>/', $dashboardYes, $deleteInputYes);
    osh_check('uninstall opt-in checkbox reflects stored yes option', str_contains($deleteInputYes[0] ?? '', 'checked'));
    osh_check('dashboard settings panel renders without PHP warnings', !str_contains($dashboardNo, 'Warning:') && !str_contains($dashboardNo, 'Fatal error') && !str_contains($dashboardYes, 'Warning:') && !str_contains($dashboardYes, 'Fatal error'));
    $dashboardMethodBody = osh_method_body($source, 'pageDashboard') ?? '';
    osh_check('dashboard 7-day audit cutoff uses WP timezone timestamps instead of DB NOW()', str_contains($dashboardMethodBody, 'wp_date(\'Y-m-d H:i:s\', $nowTimestamp - 7 * DAY_IN_SECONDS)') && !str_contains($dashboardMethodBody, 'DATE_SUB(NOW()'), '');
    $pricingMethodBody = osh_method_body($source, 'pagePricing') ?? '';
    osh_check('group-currency category select no longer references undefined editing row', $pricingMethodBody !== '' && !str_contains($pricingMethodBody, '$editing'));
    osh_check('catalog pagination uses deterministic ID ordering across pages', str_contains($pricingMethodBody, "'orderby' => 'ID'") && str_contains($pricingMethodBody, "'order' => 'DESC'"));

    // 6. Real handler behavior with nonce-guarded POST payloads and captured redirects.
    $campaignsTable = OSH_Plugin::table('campaigns');
    $campaignProductsTable = OSH_Plugin::table('campaign_products');
    $priceRulesTable = OSH_Plugin::table('price_rules');
    $rulesTable = OSH_Plugin::table('rules');
    $oldCurrencyRates = get_option('osh_currency_rates', null);
    $oldOwnershipPolicies = get_option('osh_campaign_ownership_policies', null);
    $createdCampaignIds = [];
    $createdPriceRuleIds = [];
    $createdRuleIds = [];
    $oldPostForTest = $_POST;
    $oldRequestForTest = $_REQUEST;
    $previewTransientKeys = ['osh_price_preview_' . get_current_user_id(), 'osh_currency_preview_' . get_current_user_id(), 'osh_currency_group_preview_' . get_current_user_id(), 'osh_currency_batch_' . get_current_user_id()];
    foreach ($previewTransientKeys as $key) {
        delete_transient($key);
    }
    try {
        // General settings opt-in save.
        update_option('osh_delete_data_on_uninstall', 'yes', false);
        $generalOff = osh_post([OSH_Plugin::class, 'saveGeneral'], ['osh_nonce' => wp_create_nonce('osh_save_general')]);
        osh_check('general settings form saves unchecked opt-in as no', ($generalOff['type'] ?? '') === 'success' && get_option('osh_delete_data_on_uninstall') === 'no', $generalOff);
        $generalOn = osh_post([OSH_Plugin::class, 'saveGeneral'], ['osh_nonce' => wp_create_nonce('osh_save_general'), 'delete_data' => '1']);
        osh_check('general settings form saves checked opt-in as yes', ($generalOn['type'] ?? '') === 'success' && get_option('osh_delete_data_on_uninstall') === 'yes', $generalOn);

        // Campaign save guards.
        $campaignPost = [
            'campaign_id' => '0',
            'name' => 'OSH Completion Campaign ' . $suffix,
            'description' => '',
            'start_at' => wp_date('Y-m-d\TH:i', time() - 3600),
            'end_at' => wp_date('Y-m-d\TH:i', time() + 3600),
            'type' => 'percent',
            'amount' => '10',
            'round_to' => '1000',
            'channels' => ['telegram'],
            'category' => '0',
            'products' => [(string) $aId],
            'variations' => [],
            'osh_nonce' => wp_create_nonce('osh_save_campaign'),
        ];
        $campaignCountBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}");
        $missingEdit = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, ['campaign_id' => '99999999']));
        osh_check('saving a nonexistent edited campaign is rejected without writes', ($missingEdit['type'] ?? '') === 'error' && str_contains($missingEdit['notice'], 'پیدا نشد') && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}") === $campaignCountBefore, $missingEdit);

        $badCategoryCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, ['category' => '99999999', 'products' => []]));
        osh_check('campaign save rejects a nonexistent category before writing', ($badCategoryCampaign['type'] ?? '') === 'error' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}") === $campaignCountBefore, $badCategoryCampaign);

        $badVariationCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, ['variations' => ['malformed']]));
        osh_check('campaign save rejects malformed variation pairs without writing', ($badVariationCampaign['type'] ?? '') === 'error' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}") === $campaignCountBefore, $badVariationCampaign);

        $badAmountCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, ['amount' => '1e400']));
        osh_check('campaign save rejects a non-finite discount amount', ($badAmountCampaign['type'] ?? '') === 'error' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}") === $campaignCountBefore, $badAmountCampaign);

        $badProductCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, ['products' => ['99999999']]));
        osh_check('campaign save rejects a nonexistent product before writing', ($badProductCampaign['type'] ?? '') === 'error' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$campaignsTable}") === $campaignCountBefore, $badProductCampaign);

        $validCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, [
            'products' => [(string) $parentId],
            'variations' => [$parentId . ':' . $variationId],
            'phase' => 'save',
        ]));
        $savedCampaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$campaignsTable} WHERE name = %s ORDER BY id DESC LIMIT 1", $campaignPost['name']));
        if ($savedCampaign) {
            $createdCampaignIds[] = (int) $savedCampaign->id;
        }
        $savedPairs = $savedCampaign ? $wpdb->get_results($wpdb->prepare("SELECT product_id, variation_id FROM {$campaignProductsTable} WHERE campaign_id = %d ORDER BY variation_id", (int) $savedCampaign->id)) : [];
        osh_check('valid campaign save inserts campaign, product and variation rows', ($validCampaign['type'] ?? '') === 'success' && $savedCampaign && $savedCampaign->status === 'draft' && count($savedPairs) === 2 && (int) $savedPairs[0]->product_id === $parentId && (int) $savedPairs[0]->variation_id === 0 && (int) $savedPairs[1]->variation_id === $variationId && OSH_Campaigns::ownershipPolicy((int) $savedCampaign->id) === 'skip', [$validCampaign, $savedPairs]);

        $dupName = 'OSH Completion Duplicate Variation ' . $suffix;
        $dupVariationCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, [
            'name' => $dupName,
            'products' => [(string) $parentId],
            'variations' => [$parentId . ':' . $variationId, $parentId . ':' . $variationId],
        ]));
        $dupCampaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$campaignsTable} WHERE name = %s ORDER BY id DESC LIMIT 1", $dupName));
        if ($dupCampaign) {
            $createdCampaignIds[] = (int) $dupCampaign->id;
        }
        $dupRows = $dupCampaign ? $wpdb->get_results($wpdb->prepare("SELECT product_id, variation_id FROM {$campaignProductsTable} WHERE campaign_id = %d ORDER BY variation_id", (int) $dupCampaign->id)) : [];
        osh_check('duplicate variation pair input is deduplicated and saves without partial failure', ($dupVariationCampaign['type'] ?? '') === 'success' && $dupCampaign && count($dupRows) === 2 && (int) $dupRows[1]->variation_id === $variationId, [$dupVariationCampaign, $dupRows]);

        $marketRateBody = osh_method_body($source, 'saveMarketRate') ?? '';
        $productMarketBody = osh_method_body($source, 'saveProductMarket') ?? '';
        $deleteCampaignBody = osh_method_body($source, 'deleteCampaignHandler') ?? '';
        osh_check('remaining admin write handlers verify database writes before reporting success', str_contains($marketRateBody, 'if (!$inserted') && str_contains($productMarketBody, "=== false") && str_contains($deleteCampaignBody, "!== 1"), '');

        if ($savedCampaign) {
            $campaignId = (int) $savedCampaign->id;
            $updatedName = 'OSH Completion Updated ' . $suffix;
            $updatedCampaign = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, [
                'campaign_id' => (string) $campaignId,
                'name' => $updatedName,
                'overwrite_owned' => '1',
                'products' => [(string) $aId],
                'variations' => [],
            ]));
            $afterUpdate = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$campaignsTable} WHERE id = %d", $campaignId));
            $updatedProducts = array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT product_id FROM {$campaignProductsTable} WHERE campaign_id = %d", $campaignId)));
            osh_check('valid campaign update replaces selections and stores explicit ownership policy', ($updatedCampaign['type'] ?? '') === 'success' && $afterUpdate && $afterUpdate->name === $updatedName && $updatedProducts === [$aId] && OSH_Campaigns::ownershipPolicy($campaignId) === 'overwrite', [$updatedCampaign, $afterUpdate, $updatedProducts]);

            $wpdb->update($campaignsTable, ['status' => 'running'], ['id' => $campaignId]);
            $runningEdit = osh_post([OSH_Plugin::class, 'saveCampaign'], array_merge($campaignPost, ['campaign_id' => (string) $campaignId, 'name' => 'OSH Running Edit ' . $suffix]));
            $stillName = (string) $wpdb->get_var($wpdb->prepare("SELECT name FROM {$campaignsTable} WHERE id = %d", $campaignId));
            osh_check('editing a running campaign is rejected and leaves it unchanged', ($runningEdit['type'] ?? '') === 'error' && str_contains($runningEdit['notice'], 'در حال اجرا') && $stillName === $updatedName, $runningEdit);
            $wpdb->update($campaignsTable, ['status' => 'draft'], ['id' => $campaignId]);
        }

        // Channel price rule guards and delete semantics.
        $ruleBase = [
            'channel' => 'telegram',
            'category' => '0',
            'mode' => 'percent',
            'amount' => '5',
            'round' => '1000',
            'product' => '0',
            'priority' => '10',
            'osh_nonce' => wp_create_nonce('osh_save_channel_rule'),
        ];
        $priceRuleMaxBefore = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$priceRulesTable}");
        $badChannelAmount = osh_post([OSH_Plugin::class, 'saveChannelRule'], array_merge($ruleBase, ['amount' => '1e400']));
        $badChannelCategory = osh_post([OSH_Plugin::class, 'saveChannelRule'], array_merge($ruleBase, ['category' => '99999999']));
        $badChannelProduct = osh_post([OSH_Plugin::class, 'saveChannelRule'], array_merge($ruleBase, ['product' => '99999999']));
        osh_check('channel rule save rejects non-finite amount, invalid category and missing product without inserts', ($badChannelAmount['type'] ?? '') === 'error' && ($badChannelCategory['type'] ?? '') === 'error' && ($badChannelProduct['type'] ?? '') === 'error' && (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$priceRulesTable}") === $priceRuleMaxBefore, [$badChannelAmount, $badChannelCategory, $badChannelProduct]);
        $savedRule = osh_post([OSH_Plugin::class, 'saveChannelRule'], $ruleBase);
        $newPriceRuleId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$priceRulesTable} WHERE id > %d ORDER BY id DESC LIMIT 1", $priceRuleMaxBefore));
        if ($newPriceRuleId) {
            $createdPriceRuleIds[] = $newPriceRuleId;
        }
        osh_check('valid channel rule save inserts one finite rule', ($savedRule['type'] ?? '') === 'success' && $newPriceRuleId > 0, $savedRule);
        $missingRuleDelete = osh_post([OSH_Plugin::class, 'deleteChannelRule'], ['rule_id' => '99999999', 'osh_nonce' => wp_create_nonce('osh_delete_channel_rule')]);
        osh_check('deleting a nonexistent channel rule is reported as an error', ($missingRuleDelete['type'] ?? '') === 'error', $missingRuleDelete);
        if ($newPriceRuleId) {
            $validRuleDelete = osh_post([OSH_Plugin::class, 'deleteChannelRule'], ['rule_id' => (string) $newPriceRuleId, 'osh_nonce' => wp_create_nonce('osh_delete_channel_rule')]);
            $stillRule = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$priceRulesTable} WHERE id = %d", $newPriceRuleId));
            osh_check('valid channel rule delete removes the row', ($validRuleDelete['type'] ?? '') === 'success' && $stillRule === 0, $validRuleDelete);
        }

        // Automation rule guards.
        $autoBase = [
            'name' => 'OSH Completion Rule ' . $suffix,
            'channel' => 'telegram',
            'category' => '0',
            'operator' => 'lte',
            'threshold' => '5',
            'rule_action' => 'notify',
            'osh_nonce' => wp_create_nonce('osh_save_rule'),
        ];
        $autoMaxBefore = (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$rulesTable}");
        $badAutoName = osh_post([OSH_Plugin::class, 'saveRule'], array_merge($autoBase, ['name' => '   ']));
        $badAutoCategory = osh_post([OSH_Plugin::class, 'saveRule'], array_merge($autoBase, ['category' => '99999999']));
        $badAutoThreshold = osh_post([OSH_Plugin::class, 'saveRule'], array_merge($autoBase, ['threshold' => 'abc']));
        osh_check('automation rule save rejects empty name, invalid category and non-numeric threshold', ($badAutoName['type'] ?? '') === 'error' && ($badAutoCategory['type'] ?? '') === 'error' && ($badAutoThreshold['type'] ?? '') === 'error' && (int) $wpdb->get_var("SELECT COALESCE(MAX(id), 0) FROM {$rulesTable}") === $autoMaxBefore, [$badAutoName, $badAutoCategory, $badAutoThreshold]);
        $savedAuto = osh_post([OSH_Plugin::class, 'saveRule'], $autoBase);
        $newRuleId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$rulesTable} WHERE id > %d ORDER BY id DESC LIMIT 1", $autoMaxBefore));
        if ($newRuleId) {
            $createdRuleIds[] = $newRuleId;
        }
        osh_check('valid automation rule save inserts one rule', ($savedAuto['type'] ?? '') === 'success' && $newRuleId > 0, $savedAuto);
        $missingAutoToggle = osh_post([OSH_Plugin::class, 'toggleRule'], ['rule_id' => '99999999', 'osh_nonce' => wp_create_nonce('osh_toggle_rule')]);
        $missingAutoDelete = osh_post([OSH_Plugin::class, 'deleteRule'], ['rule_id' => '99999999', 'osh_nonce' => wp_create_nonce('osh_delete_rule')]);
        osh_check('toggling or deleting a nonexistent automation rule is reported as an error', ($missingAutoToggle['type'] ?? '') === 'error' && ($missingAutoDelete['type'] ?? '') === 'error', [$missingAutoToggle, $missingAutoDelete]);
        if ($newRuleId) {
            $validAutoDelete = osh_post([OSH_Plugin::class, 'deleteRule'], ['rule_id' => (string) $newRuleId, 'osh_nonce' => wp_create_nonce('osh_delete_rule')]);
            $stillAuto = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$rulesTable} WHERE id = %d", $newRuleId));
            osh_check('valid automation rule delete removes the row', ($validAutoDelete['type'] ?? '') === 'success' && $stillAuto === 0, $validAutoDelete);
        }

        // Currency conversion and group preview handler validation.
        $sentinelRates = ['IRT' => 1.0, 'IRR' => 0.1, 'USD' => 12345.0, 'EUR' => 23456.0, 'AED' => 34567.0];
        update_option('osh_currency_rates', $sentinelRates, false);
        $badConvert = osh_post([OSH_Plugin::class, 'convertCurrency'], [
            'from' => 'USD', 'to' => 'IRT', 'amount' => '100', 'round' => '1000',
            'rate_usd' => '1e400', 'rate_eur' => '65000', 'rate_aed' => '16000',
            'osh_nonce' => wp_create_nonce('osh_convert_currency'),
        ]);
        osh_check('convertCurrency rejects non-finite rates without storing them', ($badConvert['type'] ?? '') === 'error' && get_option('osh_currency_rates') === $sentinelRates && get_transient('osh_currency_preview_' . get_current_user_id()) === false, $badConvert);

        $badGroupMargin = osh_post([OSH_Plugin::class, 'groupCurrency'], [
            'from' => 'USD', 'to' => 'IRT', 'round' => '1000',
            'rate_usd' => '70000', 'rate_eur' => '80000', 'rate_aed' => '20000',
            'margin' => '1e400', 'category' => '0', 'products' => [],
            'osh_nonce' => wp_create_nonce('osh_group_currency'),
        ]);
        $badGroupCategory = osh_post([OSH_Plugin::class, 'groupCurrency'], [
            'from' => 'USD', 'to' => 'IRT', 'round' => '1000',
            'rate_usd' => '70000', 'rate_eur' => '80000', 'rate_aed' => '20000',
            'margin' => '0', 'category' => '99999999', 'products' => [],
            'osh_nonce' => wp_create_nonce('osh_group_currency'),
        ]);
        osh_check('groupCurrency rejects non-finite margin and invalid category without storing options or preview', ($badGroupMargin['type'] ?? '') === 'error' && ($badGroupCategory['type'] ?? '') === 'error' && get_option('osh_currency_rates') === $sentinelRates && get_transient('osh_currency_group_preview_' . get_current_user_id()) === false, [$badGroupMargin, $badGroupCategory]);

        $goodConvert = osh_post([OSH_Plugin::class, 'convertCurrency'], [
            'from' => 'USD', 'to' => 'IRT', 'amount' => '100', 'round' => '1000',
            'rate_usd' => '70000', 'rate_eur' => '80000', 'rate_aed' => '20000',
            'osh_nonce' => wp_create_nonce('osh_convert_currency'),
        ]);
        $storedRates = get_option('osh_currency_rates', []);
        $convertPreview = get_transient('osh_currency_preview_' . get_current_user_id());
        osh_check('valid convertCurrency stores finite rates and previews the conversion', ($goodConvert['type'] ?? '') === 'success' && abs((float) ($storedRates['USD'] ?? 0) - 70000.0) < 0.01 && is_array($convertPreview) && (float) ($convertPreview['rounded'] ?? 0) === 7000000.0, [$goodConvert, $storedRates, $convertPreview]);

        $goodGroup = osh_post([OSH_Plugin::class, 'groupCurrency'], [
            'from' => 'USD', 'to' => 'IRT', 'round' => '1000',
            'rate_usd' => '70000', 'rate_eur' => '80000', 'rate_aed' => '20000',
            'margin' => '10', 'category' => (string) $termId, 'products' => [],
            'osh_nonce' => wp_create_nonce('osh_group_currency'),
        ]);
        $groupPreview = get_transient('osh_currency_group_preview_' . get_current_user_id());
        $groupIdLabels = is_array($groupPreview) ? array_map(static fn ($row) => (int) $row['product_id'], $groupPreview['rows'] ?? []) : [];
        osh_check('valid groupCurrency previews only the valid category selection', ($goodGroup['type'] ?? '') === 'success' && $groupPreview && array_values(array_unique($groupIdLabels)) === [$aId], [$goodGroup, $groupIdLabels]);

        // Pricing preview handler rejects invalid category/non-finite amount.
        $badPriceCategory = osh_post([OSH_Plugin::class, 'applyPricing'], [
            'mode' => 'percent', 'amount' => '10', 'round' => '1000', 'category' => '99999999',
            'products' => [], 'phase' => 'preview', 'osh_nonce' => wp_create_nonce('osh_apply_pricing'),
        ]);
        $badPriceAmount = osh_post([OSH_Plugin::class, 'applyPricing'], [
            'mode' => 'percent', 'amount' => '1e400', 'round' => '1000', 'category' => '0',
            'products' => [], 'phase' => 'preview', 'osh_nonce' => wp_create_nonce('osh_apply_pricing'),
        ]);
        osh_check('applyPricing preview rejects invalid category and non-finite amount without a preview', ($badPriceCategory['type'] ?? '') === 'error' && ($badPriceAmount['type'] ?? '') === 'error' && get_transient('osh_price_preview_' . get_current_user_id()) === false, [$badPriceCategory, $badPriceAmount]);
    } finally {
        $_POST = $oldPostForTest;
        $_REQUEST = $oldRequestForTest;
        foreach ($previewTransientKeys as $key) {
            delete_transient($key);
        }
        if ($oldCurrencyRates === null || $oldCurrencyRates === false) {
            delete_option('osh_currency_rates');
        } else {
            update_option('osh_currency_rates', $oldCurrencyRates, false);
        }
        if ($oldOwnershipPolicies === null || $oldOwnershipPolicies === false) {
            delete_option('osh_campaign_ownership_policies');
        } else {
            update_option('osh_campaign_ownership_policies', $oldOwnershipPolicies, false);
        }
        foreach ($createdCampaignIds as $createdCampaignId) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions('osh_campaign_start', [$createdCampaignId], 'omniseller-hub');
                as_unschedule_all_actions('osh_campaign_end', [$createdCampaignId], 'omniseller-hub');
            }
            $wpdb->delete($campaignProductsTable, ['campaign_id' => $createdCampaignId], ['%d']);
            $wpdb->delete($campaignsTable, ['id' => $createdCampaignId], ['%d']);
        }
        foreach ($createdPriceRuleIds as $createdPriceRuleId) {
            $wpdb->delete($priceRulesTable, ['id' => $createdPriceRuleId], ['%d']);
        }
        foreach ($createdRuleIds as $createdRuleId) {
            $wpdb->delete($rulesTable, ['id' => $createdRuleId], ['%d']);
        }
    }
} finally {
    if ($oldOption === null || $oldOption === false) {
        delete_option('osh_delete_data_on_uninstall');
    } else {
        update_option('osh_delete_data_on_uninstall', $oldOption, false);
    }
    foreach ($termIds as $termId) {
        $term = get_term($termId);
        if ($term && !is_wp_error($term)) {
            wp_delete_term($termId, $term->taxonomy);
        }
    }
    foreach ($productIds as $productId) {
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
}
osh_summary();
