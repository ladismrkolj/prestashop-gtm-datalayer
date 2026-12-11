<?php

declare(strict_types=1);

/**
 * GA4 DataLayer & Google Tag Manager for PrestaShop 9.
 *
 * Pushes a complete GA4 eCommerce + engagement dataLayer to Google Tag
 * Manager: the 12 core GA4 eCommerce funnel events, 3 extended eCommerce
 * events, 4 store-engagement events and 4 PrestaShop-specific
 * micro-conversions - 23 events in total.
 *
 * @author    ladismrkolj
 * @license   MIT
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    // Composer isn't always run for hand-deployed modules - fall back to a
    // tiny PSR-4 autoloader for the module's own `src/` namespace so the
    // module keeps working out of the box.
    spl_autoload_register(static function (string $class): void {
        $prefix = 'PsGa4DataLayer\\';
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

use PsGa4DataLayer\Service\GA4DataLayerFormatter;
use PsGa4DataLayer\Service\GA4UserDataBuilder;

class Ps_ga4_datalayer extends Module
{
    /* ---------------------------------------------------------------- *
     *  Configuration keys (exposed exactly as requested in the spec)
     * ---------------------------------------------------------------- */
    public const CONFIG_HEAD_SNIPPET = 'PS_GTM_HEAD_SNIPPET';
    public const CONFIG_BODY_SNIPPET = 'PS_GTM_BODY_SNIPPET';
    public const CONFIG_ENABLE_INJECTION = 'PS_GTM_ENABLE_INJECTION';
    public const CONFIG_TRACK_PROMOTIONS = 'PS_GTM_TRACK_PROMOTIONS';
    public const CONFIG_TRACK_ENGAGEMENT = 'PS_GTM_TRACK_ENGAGEMENT';

    /*
     * Optional extra configuration, required only to satisfy event #14
     * (`refund`) for credit slips created in the Back Office: an
     * admin-issued refund has no customer browser session to push a
     * dataLayer event into, so GA4's own recommendation applies - send it
     * server-to-server via the Measurement Protocol instead.
     */
    public const CONFIG_MP_MEASUREMENT_ID = 'PS_GTM_MP_MEASUREMENT_ID';
    public const CONFIG_MP_API_SECRET = 'PS_GTM_MP_API_SECRET';

    /*
     * GA4 first-party data (the "Add first-party data" checklist in GA4):
     * User-ID stitches sessions across devices, and user-provided data
     * (UPD / enhanced conversions) lets Google match conversions when the
     * cookie is missing. UPD is off by default - hashed contact data is
     * still personal data and needs a lawful basis plus consent.
     */
    public const CONFIG_TRACK_USER_ID = 'PS_GTM_TRACK_USER_ID';
    public const CONFIG_USER_PROVIDED_DATA = 'PS_GTM_USER_PROVIDED_DATA';

    /*
     * Comma-separated technical names of payment modules (e.g. "customquote")
     * whose orders are enquiries, not sales. The confirmation page of such an
     * order sends `generate_lead` instead of `purchase`, so quote requests
     * never count as revenue or as a Google Ads purchase conversion.
     */
    public const CONFIG_LEAD_PAYMENT_MODULES = 'PS_GTM_LEAD_PAYMENT_MODULES';

    private const CONFIG_KEYS = [
        self::CONFIG_HEAD_SNIPPET,
        self::CONFIG_BODY_SNIPPET,
        self::CONFIG_ENABLE_INJECTION,
        self::CONFIG_TRACK_PROMOTIONS,
        self::CONFIG_TRACK_ENGAGEMENT,
        self::CONFIG_MP_MEASUREMENT_ID,
        self::CONFIG_MP_API_SECRET,
        self::CONFIG_TRACK_USER_ID,
        self::CONFIG_USER_PROVIDED_DATA,
        self::CONFIG_LEAD_PAYMENT_MODULES,
    ];

    private const HOOKS = [
        'displayAfterBodyOpeningTag',
        'displayOrderConfirmation',
        'actionFrontControllerSetMedia',
        'actionAuthentication',
        'actionCustomerAccountAdd',
        'actionOrderSlipAdd',
    ];

    /** Cookie flag names (stored inside PrestaShop's own signed cookie jar). */
    private const COOKIE_LOGIN_PENDING = 'ga4_login_pending';
    private const COOKIE_SIGNUP_PENDING = 'ga4_signup_pending';
    private const COOKIE_ORDER_PREFIX = 'ps_ga4_order_';
    private const COOKIE_CHECKOUT_STARTED = 'ga4_checkout_started';

    private ?GA4DataLayerFormatter $formatter = null;

    private ?GA4UserDataBuilder $userDataBuilder = null;

    /** Set to true within the current request as soon as a fresh signup fires, to avoid also counting it as a login. */
    private bool $signupJustHappened = false;

    /** @var array<int, array<string, mixed>> id_product => GA4 item, populated while building view_item_list. */
    private array $lastListItemsMap = [];

    /** @var array<string, mixed>|null The current product-page GA4 item, populated while building view_item. */
    private ?array $lastCurrentItem = null;

    /** Combination shown when the product page loaded (0 = none). */
    private int $currentProductAttributeId = 0;

    /** @var array<int, array{item_variant: string, price: float}> id_product_attribute => variant data for the current product. */
    private array $currentVariants = [];

    public function __construct()
    {
        $this->name = 'ps_ga4_datalayer';
        $this->tab = 'analytics_stats';
        $this->version = '1.4.0';
        $this->author = 'ladismrkolj';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => '9.99.99'];

        parent::__construct();

        $this->displayName = $this->l('GA4 DataLayer & Google Tag Manager');
        $this->description = $this->l('Pushes a full GA4 eCommerce & engagement dataLayer to Google Tag Manager: 23 native events covering the entire PrestaShop customer journey.');
        $this->confirmUninstall = $this->l('Are you sure? All saved GTM snippets and tracking preferences will be deleted.');
    }

    /* ==================================================================
     *  Install / uninstall
     * ================================================================== */

    public function install(): bool
    {
        return parent::install()
            && $this->registerHooks()
            && $this->installDb()
            && $this->installDefaultConfiguration();
    }

    public function uninstall(): bool
    {
        foreach (self::CONFIG_KEYS as $key) {
            Configuration::deleteByName($key);
        }

        $this->uninstallDb();

        return parent::uninstall();
    }

    private function registerHooks(): bool
    {
        foreach (self::HOOKS as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }

        return true;
    }

    private function installDefaultConfiguration(): bool
    {
        return Configuration::updateValue(self::CONFIG_HEAD_SNIPPET, '', true)
            && Configuration::updateValue(self::CONFIG_BODY_SNIPPET, '', true)
            && Configuration::updateValue(self::CONFIG_ENABLE_INJECTION, 0)
            && Configuration::updateValue(self::CONFIG_TRACK_PROMOTIONS, 1)
            && Configuration::updateValue(self::CONFIG_TRACK_ENGAGEMENT, 1)
            && Configuration::updateValue(self::CONFIG_MP_MEASUREMENT_ID, '')
            && Configuration::updateValue(self::CONFIG_MP_API_SECRET, '', true)
            && Configuration::updateValue(self::CONFIG_TRACK_USER_ID, 1)
            && Configuration::updateValue(self::CONFIG_USER_PROVIDED_DATA, 0)
            && Configuration::updateValue(self::CONFIG_LEAD_PAYMENT_MODULES, '');
    }

    /**
     * Tiny auxiliary table mapping id_order => the GA4 `_ga` client id seen
     * at purchase time, so a later admin-issued refund can still be
     * attributed to the right GA4 user via the Measurement Protocol.
     */
    private function installDb(): bool
    {
        $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'ga4_order_client` (
            `id_order` INT UNSIGNED NOT NULL,
            `client_id` VARCHAR(64) NOT NULL,
            `date_add` DATETIME NOT NULL,
            PRIMARY KEY (`id_order`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';

        return (bool) Db::getInstance()->execute($sql);
    }

    private function uninstallDb(): bool
    {
        return (bool) Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ga4_order_client`');
    }

    /* ==================================================================
     *  Back Office configuration (getContent)
     * ================================================================== */

    public function getContent(): string
    {
        $output = '';

        if (Tools::isSubmit('submitPsGa4DataLayer')) {
            $output .= $this->postProcessConfiguration();
        }

        $this->context->smarty->assign([
            'ga4_module_display_name' => $this->displayName,
        ]);

        return $output
            . $this->fetch('module:' . $this->name . '/views/templates/admin/configure.tpl')
            . $this->renderForm();
    }

    private function postProcessConfiguration(): string
    {
        $headSnippet = (string) Tools::getValue(self::CONFIG_HEAD_SNIPPET);
        $bodySnippet = (string) Tools::getValue(self::CONFIG_BODY_SNIPPET);
        $mpMeasurementId = trim((string) Tools::getValue(self::CONFIG_MP_MEASUREMENT_ID));
        $mpApiSecret = trim((string) Tools::getValue(self::CONFIG_MP_API_SECRET));
        $leadModules = trim((string) Tools::getValue(self::CONFIG_LEAD_PAYMENT_MODULES));

        $ok = $this->updateRawHtmlValue(self::CONFIG_HEAD_SNIPPET, $headSnippet)
            && $this->updateRawHtmlValue(self::CONFIG_BODY_SNIPPET, $bodySnippet)
            && Configuration::updateValue(self::CONFIG_ENABLE_INJECTION, (int) Tools::getValue(self::CONFIG_ENABLE_INJECTION))
            && Configuration::updateValue(self::CONFIG_TRACK_PROMOTIONS, (int) Tools::getValue(self::CONFIG_TRACK_PROMOTIONS))
            && Configuration::updateValue(self::CONFIG_TRACK_ENGAGEMENT, (int) Tools::getValue(self::CONFIG_TRACK_ENGAGEMENT))
            && Configuration::updateValue(self::CONFIG_MP_MEASUREMENT_ID, $mpMeasurementId)
            && Configuration::updateValue(self::CONFIG_MP_API_SECRET, $mpApiSecret)
            && Configuration::updateValue(self::CONFIG_TRACK_USER_ID, (int) Tools::getValue(self::CONFIG_TRACK_USER_ID))
            && Configuration::updateValue(self::CONFIG_USER_PROVIDED_DATA, (int) Tools::getValue(self::CONFIG_USER_PROVIDED_DATA))
            && Configuration::updateValue(self::CONFIG_LEAD_PAYMENT_MODULES, $leadModules);

        return $ok
            ? $this->displayConfirmation($this->l('Settings updated successfully.'))
            : $this->displayError($this->l('Some settings could not be saved. Please try again.'));
    }

    /**
     * `Configuration::updateValue($key, $value, true)` alone is not enough
     * to guarantee a GTM `<script>` snippet survives untouched: when the
     * shop has `PS_USE_HTMLPURIFIER` enabled (PrestaShop's default), the
     * value still gets run through HTMLPurifier and script content can be
     * stripped. Temporarily disabling it around the write - then restoring
     * it - is the same safeguard used by other GTM/GA modules in the wild.
     */
    private function updateRawHtmlValue(string $key, string $value): bool
    {
        $previousPurifierState = Configuration::get('PS_USE_HTMLPURIFIER');
        Configuration::updateValue('PS_USE_HTMLPURIFIER', 0);

        $ok = Configuration::updateValue($key, $value, true);

        Configuration::updateValue('PS_USE_HTMLPURIFIER', $previousPurifierState);

        return $ok;
    }

    private function renderForm(): string
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', null, null, null, 0);
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitPsGa4DataLayer';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFieldsValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $helper->generateForm([
            $this->getSnippetsFormDefinition(),
            $this->getFirstPartyDataFormDefinition(),
            $this->getMeasurementProtocolFormDefinition(),
        ]);
    }

    /** @return array<string, mixed> */
    private function getSnippetsFormDefinition(): array
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Google Tag Manager Snippets'),
                    'icon' => 'icon-code',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Enable snippet injection'),
                        'name' => self::CONFIG_ENABLE_INJECTION,
                        'desc' => $this->l('When disabled, neither snippet below is output on the storefront - dataLayer events still fire, but nothing sends them anywhere until this is on.'),
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'active_on', 'value' => 1, 'label' => $this->l('Enabled')],
                            ['id' => 'active_off', 'value' => 0, 'label' => $this->l('Disabled')],
                        ],
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Head snippet'),
                        'name' => self::CONFIG_HEAD_SNIPPET,
                        'desc' => $this->l('Paste the raw Google Tag Manager <script> snippet Google gives you for the <head> section. It is output verbatim at the start of <body>, after the page dataLayer pushes - so the consent defaults your cookie banner sets in <head> always load before GTM.'),
                        'rows' => 8,
                        'cols' => 80,
                        'autoload_rte' => false,
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Body snippet'),
                        'name' => self::CONFIG_BODY_SNIPPET,
                        'desc' => $this->l('Paste the raw Google Tag Manager <noscript> snippet Google gives you for right after the opening <body> tag.'),
                        'rows' => 5,
                        'cols' => 80,
                        'autoload_rte' => false,
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Track promotions'),
                        'name' => self::CONFIG_TRACK_PROMOTIONS,
                        'desc' => $this->l('Fires view_promotion / select_promotion for homepage sliders and banners carrying a data-ga4-promotion-id attribute.'),
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'promo_on', 'value' => 1, 'label' => $this->l('Enabled')],
                            ['id' => 'promo_off', 'value' => 0, 'label' => $this->l('Disabled')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Track engagement'),
                        'name' => self::CONFIG_TRACK_ENGAGEMENT,
                        'desc' => $this->l('Fires search, login, sign_up and share events.'),
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'engage_on', 'value' => 1, 'label' => $this->l('Enabled')],
                            ['id' => 'engage_off', 'value' => 0, 'label' => $this->l('Disabled')],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Enquiry payment modules'),
                        'name' => self::CONFIG_LEAD_PAYMENT_MODULES,
                        'desc' => $this->l('Comma-separated technical names of payment modules whose orders are quote requests or enquiries, not sales (e.g. customquote). Their confirmation page sends generate_lead instead of purchase, so they never count as revenue. Leave empty if every order is a real sale.'),
                        'class' => 'fixed-width-xxl',
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function getFirstPartyDataFormDefinition(): array
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('First-party data (User-ID & user-provided data)'),
                    'icon' => 'icon-user',
                ],
                'description' => $this->l('These cover two of the three items in GA4\'s "Add first-party data" checklist. User-ID links a customer\'s sessions across devices and browsers. User-provided data (also called enhanced conversions) sends SHA-256 hashed contact details so Google can still match a conversion when cookies are unavailable. Both apply only to logged-in customers - nothing is ever sent for anonymous visitors.'),
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Send User-ID'),
                        'name' => self::CONFIG_TRACK_USER_ID,
                        'desc' => $this->l('Pushes the PrestaShop customer ID (an opaque internal number, never an email) plus non-identifying user properties: new/returning, customer group and newsletter status. In GTM, map the dataLayer variable "user_id" to the User ID field of your Google tag.'),
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'uid_on', 'value' => 1, 'label' => $this->l('Enabled')],
                            ['id' => 'uid_off', 'value' => 0, 'label' => $this->l('Disabled')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Send user-provided data (hashed)'),
                        'name' => self::CONFIG_USER_PROVIDED_DATA,
                        'desc' => $this->l('Off by default. Sends SHA-256 hashed email, phone and name, plus city/postcode/country, as GA4 user_data. Hashed contact data is still personal data under GDPR: enable this only if your privacy notice covers it and your consent banner gates it. Hashing happens on the server - raw values never reach the browser.'),
                        'is_bool' => true,
                        'values' => [
                            ['id' => 'upd_on', 'value' => 1, 'label' => $this->l('Enabled')],
                            ['id' => 'upd_off', 'value' => 0, 'label' => $this->l('Disabled')],
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function getMeasurementProtocolFormDefinition(): array
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Server-side refund tracking (optional)'),
                    'icon' => 'icon-refresh',
                ],
                'description' => $this->l('Admin-issued credit slips happen outside any customer browser session, so they can never reach GTM through the page dataLayer. Fill these in to send the refund event straight to GA4 via the Measurement Protocol instead. Leave both blank to skip server-side refund tracking.'),
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->l('GA4 Measurement ID'),
                        'name' => self::CONFIG_MP_MEASUREMENT_ID,
                        'desc' => $this->l('Format: G-XXXXXXXXXX (GA4 Admin > Data Streams > your web stream).'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Measurement Protocol API secret'),
                        'name' => self::CONFIG_MP_API_SECRET,
                        'desc' => $this->l('GA4 Admin > Data Streams > your web stream > Measurement Protocol API secrets.'),
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    /**
     * NOTE: values are returned raw, un-escaped. PrestaShop's admin Smarty
     * instance runs with `escape_html = true`, so every `{$fields_value...}`
     * output in HelperForm's own templates is already HTML-escaped once by
     * the framework - escaping it again here would double-encode it (e.g.
     * `<script>` -> `&lt;script&gt;` -> `&amp;lt;script&amp;gt;`, which then
     * renders back as the literal text `&lt;script&gt;` inside the
     * textarea instead of the real snippet).
     *
     * @return array<string, mixed>
     */
    private function getConfigFieldsValues(): array
    {
        return [
            self::CONFIG_ENABLE_INJECTION => $this->configBool(self::CONFIG_ENABLE_INJECTION),
            self::CONFIG_HEAD_SNIPPET => (string) Configuration::get(self::CONFIG_HEAD_SNIPPET),
            self::CONFIG_BODY_SNIPPET => (string) Configuration::get(self::CONFIG_BODY_SNIPPET),
            self::CONFIG_TRACK_PROMOTIONS => $this->configBool(self::CONFIG_TRACK_PROMOTIONS),
            self::CONFIG_TRACK_ENGAGEMENT => $this->configBool(self::CONFIG_TRACK_ENGAGEMENT),
            self::CONFIG_MP_MEASUREMENT_ID => (string) Configuration::get(self::CONFIG_MP_MEASUREMENT_ID),
            self::CONFIG_MP_API_SECRET => (string) Configuration::get(self::CONFIG_MP_API_SECRET),
            self::CONFIG_TRACK_USER_ID => $this->configBool(self::CONFIG_TRACK_USER_ID),
            self::CONFIG_USER_PROVIDED_DATA => $this->configBool(self::CONFIG_USER_PROVIDED_DATA),
            self::CONFIG_LEAD_PAYMENT_MODULES => (string) Configuration::get(self::CONFIG_LEAD_PAYMENT_MODULES),
        ];
    }

    private function configBool(string $key): bool
    {
        return (bool) (int) Configuration::get($key);
    }

    /* ==================================================================
     *  Front-end asset registration
     * ================================================================== */

    public function hookActionFrontControllerSetMedia(array $params = []): void
    {
        $this->safely(fn () => $this->doActionFrontControllerSetMedia(), 'hookActionFrontControllerSetMedia');
    }

    private function doActionFrontControllerSetMedia(): void
    {
        $controller = $this->context->controller;

        $controller->registerJavascript(
            'module-' . $this->name . '-front',
            'modules/' . $this->name . '/views/js/front.js',
            [
                'position' => 'bottom',
                'priority' => 150,
                'attribute' => 'defer',
            ]
        );

        $pageName = method_exists($controller, 'getPageName') ? $controller->getPageName() : '';

        $config = [
            'trackPromotions' => $this->configBool(self::CONFIG_TRACK_PROMOTIONS),
            'trackEngagement' => $this->configBool(self::CONFIG_TRACK_ENGAGEMENT),
            'currency' => $this->getFormatter()->currencyIsoCode(),
            'pageType' => $pageName,
        ];

        if ($pageName === 'product') {
            // NOTE: this hook fires during FrontController::init(), before
            // initContent() assigns the `product` Smarty variable - so it
            // must come from the request itself, not from Smarty.
            $productId = (int) Tools::getValue('id_product');
            if ($productId > 0) {
                $config['currentProductId'] = $productId;
            }
        }

        if (in_array($pageName, ['cart', 'checkout'], true) && $this->context->cart && $this->context->cart->id) {
            $config['cart'] = $this->getFormatter()->cartPayload($this->context->cart);
        }

        Media::addJsDef(['psGa4Config' => $config]);
    }

    /* ==================================================================
     *  Page output (hookDisplayAfterBodyOpeningTag)
     *
     *  Everything the storefront needs is printed here, at the start of
     *  <body>, and not in displayHeader:
     *   - PrestaShop computes displayHeader inside
     *     FrontController::initContent(), BEFORE listing controllers assign
     *     `listing`, and also on requests that only redirect (the login
     *     POST). This hook is called by the layout template itself, so it
     *     runs only for pages that are actually shown, once every template
     *     variable exists.
     *   - Consent banners print `gtag('consent', 'default', ...)` in
     *     <head>. Loading GTM here queues those defaults before gtm.js
     *     regardless of module hook order.
     * ================================================================== */

    public function hookDisplayAfterBodyOpeningTag(array $params = []): string
    {
        return $this->safelyRender(fn (): string => $this->doDisplayAfterBodyOpeningTag(), 'hookDisplayAfterBodyOpeningTag');
    }

    private function doDisplayAfterBodyOpeningTag(): string
    {
        $pushes = $this->buildPageLoadEvents();

        // First-party data goes first so GA4 attributes every event of the
        // page to the identified user.
        $userPayload = $this->buildUserPayload();
        if ($userPayload !== []) {
            array_unshift($pushes, $userPayload);
        }

        $injection = $this->configBool(self::CONFIG_ENABLE_INJECTION);

        $this->context->smarty->assign([
            'ga4_body_snippet' => $injection ? (string) Configuration::get(self::CONFIG_BODY_SNIPPET) : '',
            'ga4_head_snippet' => $injection ? (string) Configuration::get(self::CONFIG_HEAD_SNIPPET) : '',
            'ga4_pushes_json' => $this->jsonForScript($pushes),
            // Product data front.js reuses for click-driven events
            // (select_item, quick view, view_item_variants, wishlist...).
            'ga4_page_json' => $this->jsonForScript([
                'listItems' => $this->lastListItemsMap ?: new stdClass(),
                'currentItem' => $this->lastCurrentItem,
                'idProductAttribute' => $this->currentProductAttributeId,
                'variants' => $this->currentVariants ?: new stdClass(),
            ]),
        ]);

        return $this->fetch('module:' . $this->name . '/views/templates/hook/body_open.tpl');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildPageLoadEvents(): array
    {
        $events = [];
        $controller = $this->context->controller;
        $pageName = ($controller && method_exists($controller, 'getPageName')) ? $controller->getPageName() : '';

        switch ($pageName) {
            case 'category':
            case 'manufacturer':
            case 'supplier':
                $events[] = $this->buildViewItemListEvent($pageName);
                break;

            case 'search':
                if ($this->configBool(self::CONFIG_TRACK_ENGAGEMENT)) {
                    $events[] = $this->buildSearchEvent();
                }
                $events[] = $this->buildViewItemListEvent($pageName);
                break;

            case 'product':
                $events[] = $this->buildViewItemEvent();
                break;

            case 'cart':
                $events[] = $this->buildViewCartEvent();
                break;

            case 'checkout':
                $events[] = $this->buildBeginCheckoutEvent();
                break;
        }

        if ($this->configBool(self::CONFIG_TRACK_ENGAGEMENT)) {
            // A pending login/sign_up flag is only meaningful while the
            // visitor is actually authenticated. Without this guard a flag
            // left over from an earlier request (e.g. one that never
            // rendered a header, or a session that was since logged out)
            // could surface on a later page - notably the login page
            // itself, before any credentials were entered. When not logged
            // in, the flag is consumed and discarded rather than emitted.
            $isLogged = $this->customerIsLogged();

            $login = $this->consumeCookieEvent(self::COOKIE_LOGIN_PENDING, 'login', ['method' => 'email']);
            $signup = $this->consumeCookieEvent(self::COOKIE_SIGNUP_PENDING, 'sign_up', ['method' => 'email']);

            if ($isLogged) {
                $events[] = $login;
                $events[] = $signup;
            }
        }

        return array_values(array_filter($events));
    }

    private function buildViewItemListEvent(string $pageName): ?array
    {
        $listing = $this->context->smarty->getTemplateVars('listing');
        $products = is_array($listing) ? ($listing['products'] ?? []) : [];

        if (!is_array($products) || $products === []) {
            return null;
        }

        [$listId, $listName] = $this->resolveListMeta($pageName);
        $payload = $this->getFormatter()->productList($products, $listId, $listName);

        if (empty($payload['items'])) {
            return null;
        }

        foreach (array_values($products) as $index => $row) {
            if ((!is_array($row) && !$row instanceof ArrayAccess) || !isset($payload['items'][$index])) {
                continue;
            }
            $idProduct = (int) $this->extractId($row, ['id_product', 'id']);
            if ($idProduct > 0) {
                $this->lastListItemsMap[$idProduct] = $payload['items'][$index];
            }
        }

        return [
            'event' => 'view_item_list',
            'ecommerce' => array_merge(
                ['item_list_id' => $listId, 'item_list_name' => $listName],
                $payload
            ),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function resolveListMeta(string $pageName): array
    {
        $formatter = $this->getFormatter();

        switch ($pageName) {
            case 'category':
                $category = $this->context->smarty->getTemplateVars('category');
                $id = $this->extractId($category, ['id_category', 'id']);
                $name = $formatter->clean((string) $this->extractField($category, ['name']));

                return ['category_' . $id, $name !== '' ? $name : 'Category'];

            case 'manufacturer':
                $manufacturer = $this->context->smarty->getTemplateVars('manufacturer');
                $id = $this->extractId($manufacturer, ['id_manufacturer', 'id']);
                $name = $formatter->clean((string) $this->extractField($manufacturer, ['name']));

                return ['brand_' . $id, $name !== '' ? $name : 'Brand'];

            case 'supplier':
                $supplier = $this->context->smarty->getTemplateVars('supplier');
                $id = $this->extractId($supplier, ['id_supplier', 'id']);
                $name = $formatter->clean((string) $this->extractField($supplier, ['name']));

                return ['supplier_' . $id, $name !== '' ? $name : 'Supplier'];

            case 'search':
                return ['search_results', 'Search Results'];

            default:
                return ['list', 'Product List'];
        }
    }

    /** @param array<int, string> $keys */
    private function extractId(mixed $subject, array $keys): string
    {
        $value = $this->extractField($subject, $keys);

        return $value !== null ? (string) $value : '0';
    }

    /** @param array<int, string> $keys */
    private function extractField(mixed $subject, array $keys): mixed
    {
        foreach ($keys as $key) {
            if ((is_array($subject) || $subject instanceof ArrayAccess) && isset($subject[$key])) {
                return $subject[$key];
            }
            if (is_object($subject) && isset($subject->{$key})) {
                return $subject->{$key};
            }
        }

        return null;
    }

    private function buildViewItemEvent(): ?array
    {
        $product = $this->context->smarty->getTemplateVars('product');
        if ($product === null) {
            return null;
        }

        $idProduct = (int) $this->extractId($product, ['id_product', 'id']);
        if ($idProduct <= 0) {
            return null;
        }

        try {
            $productObject = new Product($idProduct, false, (int) $this->context->language->id);
        } catch (Throwable $e) {
            return null;
        }

        $idProductAttribute = (int) ($this->extractField($product, ['id_product_attribute']) ?? 0);
        $price = $this->extractField($product, ['price_amount', 'price_tax_incl', 'price_wt']);

        $formatter = $this->getFormatter();
        $item = $formatter->productItem($productObject, $idProductAttribute, [
            'price' => $price !== null ? $formatter->toFloat($price) : null,
        ]);

        $this->lastCurrentItem = $item;
        $this->currentProductAttributeId = $idProductAttribute;
        $this->currentVariants = $formatter->variantsForProduct($idProduct);

        return [
            'event' => 'view_item',
            'ecommerce' => [
                'currency' => $formatter->currencyIsoCode(),
                'value' => $item['price'] ?? 0.0,
                'items' => [$item],
            ],
        ];
    }

    private function buildViewCartEvent(): ?array
    {
        $cart = $this->context->cart;
        if (!$cart || !$cart->id) {
            return null;
        }

        $payload = $this->getFormatter()->cartPayload($cart);
        if (empty($payload['items'])) {
            return null;
        }

        return ['event' => 'view_cart', 'ecommerce' => $payload];
    }

    private function buildBeginCheckoutEvent(): ?array
    {
        $cart = $this->context->cart;
        if (!$cart || !$cart->id) {
            return null;
        }

        $payload = $this->getFormatter()->cartPayload($cart);
        if (empty($payload['items'])) {
            return null;
        }

        // Every checkout step reloads the order page: send begin_checkout
        // once per cart content, not once per step.
        $signature = (int) $cart->id . ':' . md5((string) json_encode(array_map(
            static fn (array $item): array => [$item['item_id'] ?? '', $item['item_variant'] ?? '', $item['quantity'] ?? 1],
            $payload['items']
        )));
        if ((string) $this->context->cookie->{self::COOKIE_CHECKOUT_STARTED} === $signature) {
            return null;
        }
        $this->context->cookie->{self::COOKIE_CHECKOUT_STARTED} = $signature;
        $this->context->cookie->write();

        return ['event' => 'begin_checkout', 'ecommerce' => $payload];
    }

    private function buildSearchEvent(): ?array
    {
        $searchTerm = Tools::getValue('s');
        if (!is_string($searchTerm) || trim($searchTerm) === '') {
            $searchTerm = Tools::getValue('search_query');
        }
        $searchTerm = is_string($searchTerm) ? trim($searchTerm) : '';

        if ($searchTerm === '') {
            return null;
        }

        return ['event' => 'search', 'search_term' => $this->getFormatter()->clean($searchTerm)];
    }

    private function customerIsLogged(): bool
    {
        try {
            $customer = $this->context->customer ?? null;

            return $customer !== null
                && method_exists($customer, 'isLogged')
                && $customer->isLogged();
        } catch (Throwable $e) {
            $this->logWarning('customerIsLogged', $e);

            return false;
        }
    }

    private function consumeCookieEvent(string $cookieKey, string $eventName, array $extra = []): ?array
    {
        $cookie = $this->context->cookie;
        if (empty($cookie->{$cookieKey})) {
            return null;
        }

        $cookie->{$cookieKey} = 0;
        $cookie->write();

        return array_merge(['event' => $eventName], $extra);
    }

    /* ==================================================================
     *  Purchase (hookDisplayOrderConfirmation) + dedup safeguard
     * ================================================================== */

    public function hookDisplayOrderConfirmation(array $params = []): string
    {
        return $this->safelyRender(fn (): string => $this->doDisplayOrderConfirmation($params), 'hookDisplayOrderConfirmation');
    }

    private function doDisplayOrderConfirmation(array $params): string
    {
        $order = $params['order'] ?? $params['objOrder'] ?? null;
        if (!($order instanceof Order) || !$order->id) {
            return '';
        }

        $cookieKey = self::COOKIE_ORDER_PREFIX . (int) $order->id;
        if (!empty($this->context->cookie->{$cookieKey})) {
            // Already pushed for this order - refreshing the confirmation
            // page must never send a duplicate conversion.
            return '';
        }

        $payload = $this->getFormatter()->orderPayload($order);
        if (empty($payload['items']) && $payload['value'] <= 0.0) {
            return '';
        }

        $this->context->cookie->{$cookieKey} = 1;
        $this->context->cookie->write();

        $isLead = $this->isLeadOrder($order);
        if (!$isLead) {
            // Only real sales are linked to a GA client id for later refunds.
            $this->persistClientIdForOrder((int) $order->id);
        }

        $this->context->smarty->assign('ga4_purchase_json', $this->jsonForScript([
            'event' => $isLead ? 'generate_lead' : 'purchase',
            'ecommerce' => $payload,
        ]));

        return $this->fetch('module:' . $this->name . '/views/templates/hook/purchase.tpl');
    }

    /** True when the order was placed with one of the "enquiry payment modules". */
    private function isLeadOrder(Order $order): bool
    {
        $configured = strtolower((string) Configuration::get(self::CONFIG_LEAD_PAYMENT_MODULES));
        if ($configured === '') {
            return false;
        }

        $leadModules = array_filter(array_map('trim', explode(',', $configured)));

        return in_array(strtolower(trim((string) ($order->module ?? ''))), $leadModules, true);
    }

    /* ==================================================================
     *  Login / sign-up (server-side, one-shot cookie flags)
     * ================================================================== */

    public function hookActionAuthentication(array $params = []): void
    {
        $this->safely(function (): void {
            if (!$this->configBool(self::CONFIG_TRACK_ENGAGEMENT) || $this->signupJustHappened) {
                return;
            }

            $this->context->cookie->{self::COOKIE_LOGIN_PENDING} = 1;
            $this->context->cookie->write();
        }, 'hookActionAuthentication');
    }

    public function hookActionCustomerAccountAdd(array $params = []): void
    {
        $this->safely(function (): void {
            $this->signupJustHappened = true;

            if (!$this->configBool(self::CONFIG_TRACK_ENGAGEMENT)) {
                return;
            }

            $this->context->cookie->{self::COOKIE_SIGNUP_PENDING} = 1;
            $this->context->cookie->{self::COOKIE_LOGIN_PENDING} = 0;
            $this->context->cookie->write();
        }, 'hookActionCustomerAccountAdd');
    }

    /* ==================================================================
     *  Refund (hookActionOrderSlipAdd) -> GA4 Measurement Protocol
     * ================================================================== */

    public function hookActionOrderSlipAdd(array $params = []): void
    {
        $this->safely(fn () => $this->doActionOrderSlipAdd($params), 'hookActionOrderSlipAdd');
    }

    private function doActionOrderSlipAdd(array $params): void
    {
        $order = $params['order'] ?? null;
        if (!($order instanceof Order) || !$order->id) {
            return;
        }

        $qtyList = $this->extractSlipQuantities($params);
        if ($qtyList === []) {
            return;
        }

        $payload = $this->getFormatter()->refundPayload($order, $qtyList);
        if (empty($payload['items'])) {
            return;
        }

        $clientId = $this->lookupClientIdForOrder((int) $order->id);
        if ($clientId !== null) {
            // Attaching user_id lets GA4 join this server-side refund to the
            // same person as the original client-side purchase, which is the
            // whole point of the User-ID feature.
            $userId = $this->configBool(self::CONFIG_TRACK_USER_ID) && (int) $order->id_customer > 0
                ? (string) (int) $order->id_customer
                : null;

            $this->sendMeasurementProtocolEvent('refund', $payload, $clientId, $userId);
        }
    }

    /**
     * PrestaShop 9 core (src/Adapter/Order/Refund/OrderSlipCreator.php)
     * dispatches this hook with both `qtyList` (a ready-made
     * id_order_detail => quantity map) and `productList` (the fuller refund
     * rows, each carrying a `quantity` key). `qtyList` is preferred; the
     * `productList` walk stays as a fallback for other code paths and
     * third-party modules that fire this hook with only that key.
     *
     * @param array<string, mixed> $params
     * @return array<int, int> id_order_detail => refunded quantity
     */
    private function extractSlipQuantities(array $params): array
    {
        $qtyList = [];

        $directQtyList = $params['qtyList'] ?? null;
        if (is_array($directQtyList)) {
            foreach ($directQtyList as $idOrderDetail => $qty) {
                $qty = (int) $qty;
                if ($qty > 0) {
                    $qtyList[(int) $idOrderDetail] = $qty;
                }
            }
        }

        if ($qtyList !== []) {
            return $qtyList;
        }

        $productList = $params['productList'] ?? $params['product_list'] ?? [];

        foreach ((array) $productList as $idOrderDetail => $row) {
            if (is_array($row)) {
                $qty = $row['quantity'] ?? $row['amount'] ?? $row['product_quantity'] ?? 0;
            } else {
                $qty = $row;
            }

            $qty = (int) $qty;
            if ($qty > 0) {
                $qtyList[(int) $idOrderDetail] = $qty;
            }
        }

        return $qtyList;
    }

    private function persistClientIdForOrder(int $idOrder): void
    {
        $clientId = $this->extractGaClientId();
        if ($clientId === null) {
            return;
        }

        Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'ga4_order_client` (`id_order`, `client_id`, `date_add`)
             VALUES (' . (int) $idOrder . ', \'' . pSQL($clientId) . '\', NOW())
             ON DUPLICATE KEY UPDATE `client_id` = \'' . pSQL($clientId) . '\', `date_add` = NOW()'
        );
    }

    private function lookupClientIdForOrder(int $idOrder): ?string
    {
        $row = Db::getInstance()->getRow(
            'SELECT `client_id` FROM `' . _DB_PREFIX_ . 'ga4_order_client` WHERE `id_order` = ' . (int) $idOrder
        );

        return !empty($row['client_id']) ? (string) $row['client_id'] : null;
    }

    /**
     * The GA4 `_ga` first-party cookie has the shape `GA1.2.<client_id part
     * 1>.<client_id part 2>`. Rebuilding `<part1>.<part2>` gives the actual
     * client_id GA4 expects in Measurement Protocol calls.
     */
    private function extractGaClientId(): ?string
    {
        if (empty($_COOKIE['_ga'])) {
            return null;
        }

        $parts = explode('.', (string) $_COOKIE['_ga']);
        if (count($parts) < 4) {
            return null;
        }

        return $parts[2] . '.' . $parts[3];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function sendMeasurementProtocolEvent(string $eventName, array $params, string $clientId, ?string $userId = null): bool
    {
        $measurementId = trim((string) Configuration::get(self::CONFIG_MP_MEASUREMENT_ID));
        $apiSecret = trim((string) Configuration::get(self::CONFIG_MP_API_SECRET));

        if ($measurementId === '' || $apiSecret === '' || $clientId === '') {
            return false;
        }

        $url = sprintf(
            'https://www.google-analytics.com/mp/collect?measurement_id=%s&api_secret=%s',
            rawurlencode($measurementId),
            rawurlencode($apiSecret)
        );

        $envelope = [
            'client_id' => $clientId,
            'events' => [[
                'name' => $eventName,
                'params' => $params,
            ]],
        ];

        if ($userId !== null && $userId !== '') {
            $envelope['user_id'] = $userId;
        }

        $body = $this->encodeJson($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($body === false) {
            return false;
        }

        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 5,
                    CURLOPT_CONNECTTIMEOUT => 3,
                ]);
                curl_exec($ch);
                $failed = curl_errno($ch) !== 0;
                curl_close($ch);

                return !$failed;
            }

            $context = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json\r\n",
                    'content' => $body,
                    'timeout' => 5,
                    'ignore_errors' => true,
                ],
            ]);

            return @file_get_contents($url, false, $context) !== false;
        } catch (Throwable $e) {
            $this->logWarning('sendMeasurementProtocolEvent', $e);

            return false;
        }
    }

    /* ==================================================================
     *  Misc helpers
     * ================================================================== */

    /**
     * Runs a hook body, swallowing (and logging) any Throwable.
     *
     * Analytics is strictly non-essential to serving a page: a bug in this
     * module - or an unexpected data shape handed to it by the theme, core,
     * or another module - must never take the storefront down. Because
     * PrestaShop renders inside an output buffer, an uncaught Error thrown
     * from a hook discards the buffer and the visitor gets a blank page
     * with empty source rather than a readable error. Catching Throwable
     * (not just Exception) at every hook boundary is what keeps a broken
     * dataLayer merely a broken dataLayer.
     */
    private function safely(callable $callback, string $context): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            $this->logWarning($context, $e);
        }
    }

    /**
     * Same guarantee as {@see self::safely()}, for hooks that must return
     * markup: on failure the hook contributes an empty string, so the page
     * renders normally minus this module's snippet.
     */
    private function safelyRender(callable $callback, string $context): string
    {
        try {
            return (string) $callback();
        } catch (Throwable $e) {
            $this->logWarning($context, $e);

            return '';
        }
    }

    /**
     * JSON safe to print inside an inline <script>: `<`, `>`, `&` and quotes
     * are \u-escaped, so no product name, search term or category label can
     * close the tag or open a comment. UTF-8 text stays as-is.
     */
    private function jsonForScript(mixed $data): string
    {
        $json = $this->encodeJson(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $json === false ? 'null' : $json;
    }

    /**
     * json_encode() with the shortest round-trip float format, so 23.33 is
     * sent as 23.33 and not 23.329999999999998 on hosts whose php.ini sets
     * serialize_precision = 17.
     */
    private function encodeJson(mixed $data, int $flags): string|false
    {
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            return json_encode($data, $flags);
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
    }

    private function getFormatter(): GA4DataLayerFormatter
    {
        if ($this->formatter === null) {
            $this->formatter = new GA4DataLayerFormatter($this->context);
        }

        return $this->formatter;
    }

    private function getUserDataBuilder(): GA4UserDataBuilder
    {
        if ($this->userDataBuilder === null) {
            $this->userDataBuilder = new GA4UserDataBuilder($this->context);
        }

        return $this->userDataBuilder;
    }

    /**
     * The first-party data block pushed ahead of every page's events.
     *
     * Order matters: GA4 must know the user_id BEFORE any event fires,
     * otherwise the first event of the session is attributed to an
     * anonymous user. hookDisplayHeader therefore pushes this first, then
     * the page-load events, then the GTM container snippet.
     *
     * @return array<string, mixed> empty when there is nothing to say
     */
    private function buildUserPayload(): array
    {
        $builder = $this->getUserDataBuilder();
        $payload = [];

        if ($this->configBool(self::CONFIG_TRACK_USER_ID)) {
            $userId = $builder->userId();
            if ($userId !== null) {
                $payload['user_id'] = $userId;
            }

            $properties = $builder->userProperties();
            if ($properties !== []) {
                $payload['user_properties'] = $properties;
            }
        }

        if ($this->configBool(self::CONFIG_USER_PROVIDED_DATA)) {
            $userData = $builder->userData();
            if ($userData !== []) {
                $payload['user_data'] = $userData;
            }
        }

        return $payload;
    }

    /**
     * Logging is itself a database write and can therefore fail (DB down,
     * table locked, logger misconfigured). Since this runs *inside* the
     * catch blocks that keep the storefront alive, it must never be the
     * thing that throws - hence the nested try/catch swallowing everything.
     */
    private function logWarning(string $context, Throwable $e): void
    {
        try {
            if (class_exists(PrestaShopLogger::class)) {
                PrestaShopLogger::addLog(
                    sprintf('[%s] %s - %s', $this->name, $context, $e->getMessage()),
                    2,
                    null,
                    'Ps_ga4_datalayer',
                    0,
                    true
                );
            }
        } catch (Throwable $loggingFailure) {
            // Deliberately empty: nothing useful can be done here, and
            // rethrowing would blank the page this class exists to protect.
        }
    }
}
