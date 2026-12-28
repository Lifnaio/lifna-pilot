<?php

namespace App\Services\Demo;

/**
 * The simulated suites, browser journeys and runs behind Testing in a demonstration environment. Data only, and the
 * same on every load: `at` is minutes ago. Every site and result is fictional, and nothing here was ever run.
 */
final class DemoTestingWorld
{
    private const SHOP = 'fernhill/fernhill-drupal';

    private const AUCTIONS = 'fernhill/saltmarsh-auctions';

    private const BROCHURE = 'fernhill/harbour-lane-site';

    private const PILOT = 'Lifnaio/lifna-pilot';

    /** @return array<string, array{type: string, repository: string, name: string, command: string, trigger: string, timeout: int, required: bool, state?: string, enabled?: bool, run?: string}> */
    public static function suites(): array
    {
        return [
            'shop-phpunit' => ['type' => 'phpunit', 'repository' => self::SHOP, 'name' => 'Drupal tests', 'command' => 'vendor/bin/phpunit', 'trigger' => 'pull_request', 'timeout' => 20, 'required' => true, 'run' => 'run-1040'],
            'shop-phpstan' => ['type' => 'phpstan', 'repository' => self::SHOP, 'name' => 'PHPStan', 'command' => 'vendor/bin/phpstan analyse', 'trigger' => 'pull_request', 'timeout' => 10, 'required' => true, 'run' => 'run-1033'],
            'shop-journeys' => ['type' => 'playwright', 'repository' => self::SHOP, 'name' => 'Shop journeys', 'command' => 'npx playwright test', 'trigger' => 'nightly', 'timeout' => 15, 'required' => false, 'run' => 'run-1042'],
            'auctions-phpunit' => ['type' => 'phpunit', 'repository' => self::AUCTIONS, 'name' => 'Lot and bid tests', 'command' => 'vendor/bin/phpunit', 'trigger' => 'pull_request', 'timeout' => 20, 'required' => true, 'run' => 'run-1035'],
            'auctions-visual' => ['type' => 'visual', 'repository' => self::AUCTIONS, 'name' => 'Page pictures', 'command' => 'npx playwright test --grep @visual', 'trigger' => 'nightly', 'timeout' => 15, 'required' => false, 'run' => 'run-1039'],
            'auctions-api' => ['type' => 'api', 'repository' => self::AUCTIONS, 'name' => 'Bidding API', 'command' => 'vendor/bin/phpunit --testsuite api', 'trigger' => 'push', 'timeout' => 10, 'required' => true, 'state' => 'disconnected'],
            'harbour-accessibility' => ['type' => 'accessibility', 'repository' => self::BROCHURE, 'name' => 'Accessibility', 'command' => 'npx playwright test --grep @a11y', 'trigger' => 'nightly', 'timeout' => 10, 'required' => false, 'run' => 'run-1034'],
            'pilot-pest' => ['type' => 'pest', 'repository' => self::PILOT, 'name' => 'Pest', 'command' => './vendor/bin/pest', 'trigger' => 'pull_request', 'timeout' => 15, 'required' => true, 'run' => 'run-1041'],
            'pilot-js' => ['type' => 'javascript', 'repository' => self::PILOT, 'name' => 'Conversation scripts', 'command' => 'npm test', 'trigger' => 'pull_request', 'timeout' => 5, 'required' => true, 'run' => 'run-1036'],
            'core-phpunit' => ['type' => 'phpunit', 'repository' => 'Lifnaio/lifna-core', 'name' => 'PHPUnit', 'command' => 'vendor/bin/phpunit', 'trigger' => 'pull_request', 'timeout' => 20, 'required' => true, 'enabled' => false],
        ];
    }

    /** @return array<string, array<string, mixed>> as Journey::toForm() shapes them, with how each stands; `regression` names the finding that keeps it failing */
    public static function journeys(): array
    {
        $examples = self::examples();
        $approved = ['status' => 'approved', 'approved_by' => 'Morgan Ellis'];

        return [
            'checkout' => [...$examples['checkout'], ...$approved, 'site' => 'fernhill-shop', 'environment' => 'Staging', 'schedule' => '6h', 'on_deployment' => true, 'file' => 'tests/browser/checkout.spec.ts', 'regression' => 'demo-checkout-journey'],
            'sign-in' => [...$examples['sign-in'], ...$approved, 'site' => 'fernhill-shop', 'environment' => 'Staging', 'schedule' => '1d', 'file' => 'tests/browser/sign-in.spec.ts'],
            'find-product' => [...$examples['search'], ...$approved, 'site' => 'fernhill-shop', 'environment' => 'Production', 'schedule' => '1h', 'file' => 'tests/browser/find-product.spec.ts'],
            'browse-catalogue' => ['name' => 'Browse the catalogue', 'description' => 'Someone opens the lot list, then a lot, and can see how to bid.', 'path' => '/lots', 'account' => 'none', 'changes_data' => false,
                'steps' => [['action' => 'click', 'target' => 'Lot 2207', 'value' => ''], ['action' => 'wait', 'target' => 'Current bid', 'value' => '']],
                'checks' => [['kind' => 'text', 'value' => 'Longcase clock'], ['kind' => 'enabled', 'value' => 'Place bid']], ...self::usual(), ...$approved, 'approved_by' => 'Priya Shah',
                'site' => 'saltmarsh', 'environment' => 'Staging', 'schedule' => '1d', 'on_deployment' => true, 'file' => 'tests/browser/browse-catalogue.spec.ts'],
            'place-bid' => [...$examples['bid'], 'status' => 'draft', 'site' => 'saltmarsh', 'environment' => 'Staging'],
            'enquiry' => [...$examples['contact'], ...$approved, 'site' => 'harbour-lane', 'environment' => 'Production', 'schedule' => '1d', 'viewport' => 'phone', 'file' => 'tests/browser/enquiry.spec.ts'],
            'pilot-help' => ['name' => 'Open the help pages', 'description' => 'Someone who isn\'t signed in can read the help.', 'path' => '/help', 'account' => 'none', 'changes_data' => false,
                'steps' => [['action' => 'click', 'target' => 'Getting started', 'value' => '']], 'checks' => [['kind' => 'text', 'value' => 'Getting started']], ...self::usual(), ...$approved, 'site' => 'pilot', 'environment' => 'Production'],
        ];
    }

    /** Prepared journeys the simulated assistant suggests from, by the words that pick each one. @return array<string, array<string, mixed>> */
    public static function examples(): array
    {
        $usual = self::usual();

        return [
            'checkout' => ['words' => ['checkout', 'buy', 'pay', 'order', 'basket'], 'name' => 'Complete a test checkout', 'description' => 'A customer puts a mug in the basket and pays with the test card.', 'path' => '/shop/stoneware-mug', 'account' => 'customer', 'changes_data' => true,
                'steps' => [['action' => 'click', 'target' => 'Add to basket', 'value' => ''], ['action' => 'click', 'target' => 'Go to checkout', 'value' => ''], ['action' => 'fill', 'target' => 'Full name', 'value' => 'Test Customer'], ['action' => 'fill', 'target' => 'Postcode', 'value' => 'TE1 1ST'],
                    ['action' => 'select', 'target' => 'Delivery', 'value' => 'Standard'], ['action' => 'click', 'target' => 'Continue to payment', 'value' => ''], ['action' => 'click', 'target' => 'Pay with the test card', 'value' => ''], ['action' => 'wait', 'target' => 'Thank you', 'value' => '']],
                'checks' => [['kind' => 'text', 'value' => 'Your order number is'], ['kind' => 'url', 'value' => '/checkout/complete']], ...$usual, 'timeout' => 90],
            'sign-in' => ['words' => ['sign in', 'log in', 'login', 'account'], 'name' => 'Sign in and open the account page', 'description' => 'A customer signs in and sees their past orders.', 'path' => '/user', 'account' => 'customer', 'changes_data' => false,
                'steps' => [['action' => 'click', 'target' => 'Orders', 'value' => '']], 'checks' => [['kind' => 'text', 'value' => 'Your orders'], ['kind' => 'no-text', 'value' => 'Access denied']], ...$usual],
            'search' => ['words' => ['search', 'find', 'look for'], 'name' => 'Find a product by searching', 'description' => 'Someone searches for a mug and opens the first result.', 'path' => '/', 'account' => 'none', 'changes_data' => false,
                'steps' => [['action' => 'fill', 'target' => 'Search the shop', 'value' => 'mug'], ['action' => 'click', 'target' => 'Search', 'value' => ''], ['action' => 'click', 'target' => 'Stoneware mug', 'value' => '']], 'checks' => [['kind' => 'text', 'value' => 'Add to basket']], ...$usual],
            'bid' => ['words' => ['bid', 'auction', 'lot'], 'name' => 'Place a bid', 'description' => 'A registered bidder bids on an open lot and is told whether they are winning.', 'path' => '/lots/2207', 'account' => 'customer', 'changes_data' => true,
                'steps' => [['action' => 'fill', 'target' => 'Your bid', 'value' => '250'], ['action' => 'click', 'target' => 'Place bid', 'value' => ''], ['action' => 'click', 'target' => 'Confirm bid', 'value' => '']], 'checks' => [['kind' => 'text', 'value' => 'You are the highest bidder']], ...$usual],
            'contact' => ['words' => ['contact', 'enquir', 'form', 'message', 'appointment'], 'name' => 'Open the enquiry form', 'description' => 'A patient finds the enquiry form and can fill it in. Nothing is sent.', 'path' => '/', 'account' => 'none', 'changes_data' => false,
                'steps' => [['action' => 'click', 'target' => 'Contact us', 'value' => ''], ['action' => 'fill', 'target' => 'Your name', 'value' => 'Test Visitor']], 'checks' => [['kind' => 'enabled', 'value' => 'Send enquiry']], ...$usual],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function runs(): array
    {
        $day = 1440;

        return [
            'run-1042' => ['name' => 'Complete a test checkout', 'suite' => 'playwright', 'journey' => 'checkout', 'repository' => self::SHOP, 'site' => 'fernhill-shop', 'environment' => 'Staging', 'status' => 'failed', 'at' => 40, 'duration' => '48.7 sec', 'commit' => 'e93b1c7', 'branch' => 'main', 'trigger' => 'Every 6 hours', 'deployment' => 'staging-318', 'previous' => 'run-1031'] + self::checkoutFailed(),
            'run-1041' => ['name' => 'Pest', 'suite' => 'pest', 'repository' => self::PILOT, 'status' => 'passed', 'at' => 95, 'duration' => '5 min 19 sec', 'commit' => '05d1787', 'branch' => 'main', 'trigger' => 'Pull request merged',
                'details' => ['counts' => ['passed' => 1846, 'failed' => 0, 'skipped' => 39, 'total' => 1885], 'ci' => 'GitHub Actions', 'note' => 'The CI provider reports totals for this suite, not each test.']],
            'run-1040' => ['name' => 'Drupal tests', 'suite' => 'phpunit', 'repository' => self::SHOP, 'status' => 'passed', 'at' => 150, 'duration' => '3 min 42 sec', 'commit' => 'e93b1c7', 'branch' => 'main', 'trigger' => 'Pull request merged',
                'results' => [['BalanceCalculatorTest', 'passed', '4.1 sec'], ['GiftCardFormTest', 'passed', '18.6 sec'], ['DeliveryOptionsTest', 'passed', '12.3 sec'], ['PriceListTest', 'skipped', '0 sec', 'Needs the trade price list, which CI doesn\'t have']], 'details' => ['ci' => 'GitHub Actions']],
            'run-1039' => ['name' => 'Browse the catalogue', 'suite' => 'visual', 'journey' => 'browse-catalogue', 'repository' => self::AUCTIONS, 'site' => 'saltmarsh', 'environment' => 'Staging', 'status' => 'failed', 'at' => 360, 'duration' => '19.4 sec', 'commit' => '9f6e2b8', 'branch' => 'main', 'trigger' => 'After a deployment', 'deployment' => 'staging-92', 'previous' => 'run-1018',
                'results' => [['Open /lots', 'passed', '3.4 sec'], ['Press "Lot 2207"', 'passed', '2.8 sec'], ['Wait for text "Current bid"', 'passed', '0.9 sec'], ['Page shows "Longcase clock"', 'passed', '0.1 sec'], ['"Place bid" can be pressed', 'passed', '0.2 sec'],
                    ['Lot page matches its approved picture', 'failed', '1.6 sec', '11.8% of the page changed. The limit is 0.5%.']],
                'details' => ['visual' => ['good' => 'lot-good', 'now' => 'lot-moved', 'changed' => '11.8%', 'limit' => '0.5%', 'finding' => 'demo-lot-page-visual'], 'files' => [['Trace', '1.2 MB'], ['Recording', '3.1 MB']]]],
            'run-1038' => ['name' => 'Open the enquiry form', 'suite' => 'playwright', 'journey' => 'enquiry', 'repository' => self::BROCHURE, 'site' => 'harbour-lane', 'environment' => 'Production', 'status' => 'passed', 'at' => 420, 'duration' => '4.8 sec', 'commit' => '1b7ac90', 'branch' => 'main', 'trigger' => 'Every day', 'deployment' => 'live-41',
                'results' => [['Open /', 'passed', '1.1 sec'], ['Press "Contact us"', 'passed', '0.9 sec'], ['Type into "Your name"', 'passed', '0.2 sec'], ['"Send enquiry" can be pressed', 'passed', '0.1 sec']]],
            'run-1037' => ['name' => 'Sign in and open the account page', 'suite' => 'playwright', 'journey' => 'sign-in', 'repository' => self::SHOP, 'site' => 'fernhill-shop', 'environment' => 'Staging', 'status' => 'flaky', 'at' => 480, 'duration' => '17.2 sec', 'commit' => 'e93b1c7', 'branch' => 'main', 'trigger' => 'Every day', 'deployment' => 'staging-318',
                'results' => [['Open /user', 'flaky', '9.8 sec', 'Timed out once, then passed when tried again'], ['Press "Orders"', 'passed', '1.4 sec'], ['Page shows "Your orders"', 'passed', '0.1 sec'], ['Page doesn\'t show "Access denied"', 'passed', '0.1 sec']],
                'details' => ['note' => 'A test that passes only on a second try isn\'t counted as a clean pass.']],
            'run-1036' => ['name' => 'Conversation scripts', 'suite' => 'javascript', 'repository' => self::PILOT, 'status' => 'passed', 'at' => 500, 'duration' => '6.4 sec', 'commit' => '05d1787', 'branch' => 'main', 'trigger' => 'Pull request merged', 'details' => ['counts' => ['passed' => 48, 'failed' => 0, 'skipped' => 0, 'total' => 48], 'ci' => 'GitHub Actions', 'note' => 'The CI provider reports totals for this suite, not each test.']],
            'run-1035' => ['name' => 'Lot and bid tests', 'suite' => 'phpunit', 'repository' => self::AUCTIONS, 'status' => 'failed', 'at' => 640, 'duration' => '2 min 11 sec', 'commit' => 'd1140ce', 'branch' => 'feature/batch-lot-closing', 'trigger' => 'Pull request',
                'results' => [['LotCloserTest: closes every finished lot', 'failed', '6.2 sec', 'Failed asserting that 11 matches expected 14.'], ['LotCloserTest: leaves open lots alone', 'passed', '1.8 sec'], ['BidIncrementTest', 'passed', '0.9 sec'], ['ReserveTest', 'passed', '1.1 sec']], 'details' => ['ci' => 'GitHub Actions']],
            'run-1034' => ['name' => 'Accessibility', 'suite' => 'accessibility', 'repository' => self::BROCHURE, 'site' => 'harbour-lane', 'environment' => 'Production', 'status' => 'passed', 'at' => 700, 'duration' => '38 sec', 'commit' => '1b7ac90', 'branch' => 'main', 'trigger' => 'Every night', 'deployment' => 'live-41',
                'results' => [['Home', 'passed', '4.1 sec'], ['Contact us', 'passed', '3.9 sec'], ['Treatments', 'passed', '5.0 sec']], 'details' => ['note' => 'Automated checks find only some accessibility problems. People still need to test the site.']],
            'run-1033' => ['name' => 'PHPStan', 'suite' => 'phpstan', 'repository' => self::SHOP, 'status' => 'cancelled', 'at' => 900, 'duration' => '12 sec', 'commit' => 'b70d114', 'branch' => 'main', 'trigger' => 'Pull request', 'details' => ['ci' => 'GitHub Actions', 'note' => 'A newer commit was pushed, so CI stopped this run.']],
            'run-1032' => ['name' => 'Find a product by searching', 'suite' => 'playwright', 'journey' => 'find-product', 'repository' => self::SHOP, 'site' => 'fernhill-shop', 'environment' => 'Production', 'status' => 'passed', 'at' => 34, 'duration' => '6.0 sec', 'commit' => 'a41c7de', 'branch' => 'main', 'trigger' => 'Every hour', 'deployment' => 'live-207',
                'results' => [['Open /', 'passed', '1.3 sec'], ['Type into "Search the shop"', 'passed', '0.2 sec'], ['Press "Search"', 'passed', '1.2 sec'], ['Press "Stoneware mug"', 'passed', '1.4 sec'], ['Page shows "Add to basket"', 'passed', '0.1 sec']]],
            'run-1031' => ['name' => 'Complete a test checkout', 'suite' => 'playwright', 'journey' => 'checkout', 'repository' => self::SHOP, 'site' => 'fernhill-shop', 'environment' => 'Staging', 'status' => 'passed', 'at' => $day, 'duration' => '24.1 sec', 'commit' => 'b70d114', 'branch' => 'main', 'trigger' => 'Every 6 hours', 'deployment' => 'staging-317',
                'results' => [['Open /shop/stoneware-mug', 'passed', '1.6 sec'], ['Press "Add to basket"', 'passed', '1.2 sec'], ['Press "Go to checkout"', 'passed', '2.4 sec'], ['Fill in delivery details', 'passed', '1.1 sec'], ['Choose "Standard" delivery', 'passed', '0.8 sec'], ['Press "Continue to payment"', 'passed', '3.1 sec'], ['Pay with the test card', 'passed', '11.8 sec'], ['Page shows "Your order number is"', 'passed', '0.3 sec']],
                'details' => ['shots' => [['checkout-good', 'Step 6, before pressing Continue to payment']]]],
            'run-1018' => ['name' => 'Browse the catalogue', 'suite' => 'visual', 'journey' => 'browse-catalogue', 'repository' => self::AUCTIONS, 'site' => 'saltmarsh', 'environment' => 'Staging', 'status' => 'passed', 'at' => 2 * $day, 'duration' => '11.0 sec', 'commit' => '41aa9d0', 'branch' => 'main', 'trigger' => 'After a deployment', 'deployment' => 'staging-91',
                'results' => [['Open /lots', 'passed', '1.7 sec'], ['Press "Lot 2207"', 'passed', '1.5 sec'], ['Wait for text "Current bid"', 'passed', '0.6 sec'], ['Page shows "Longcase clock"', 'passed', '0.1 sec'], ['"Place bid" can be pressed', 'passed', '0.2 sec'], ['Lot page matches its approved picture', 'passed', '1.2 sec']]],
        ];
    }

    /** What the checkout journey reports for as long as its regression stands, seeded or run again by hand. */
    public static function checkoutFailed(): array
    {
        return [
            'results' => [['Open /shop/stoneware-mug', 'passed', '1.7 sec'], ['Press "Add to basket"', 'passed', '1.3 sec'], ['Press "Go to checkout"', 'passed', '2.6 sec'], ['Fill in delivery details', 'passed', '1.2 sec'], ['Choose "Standard" delivery', 'passed', '0.9 sec'],
                ['Press "Continue to payment"', 'failed', '30.0 sec', 'Waited 30 seconds for the button to become active. It stayed disabled.'], ['Pay with the test card', 'skipped', '0 sec', 'Not reached'], ['Page shows "Your order number is"', 'skipped', '0 sec', 'Not reached']],
            'details' => [
                'console' => ['Failed to load resource: 503 https://postcodes.example/check?[removed]', "Uncaught (in promise) TypeError: Cannot read properties of undefined (reading 'valid')\n    at delivery.js:112"],
                'shots' => [['checkout-broken', 'Step 6, when the test stopped']], 'files' => [['Trace', '2.4 MB'], ['Recording', '6.8 MB']], 'finding' => 'demo-checkout-journey',
            ],
        ];
    }

    private static function usual(): array
    {
        return ['browser' => 'chromium', 'viewport' => 'desktop', 'schedule' => 'none', 'on_deployment' => false, 'on_pull_request' => false, 'timeout' => 60, 'notify' => 'urgent'];
    }
}
