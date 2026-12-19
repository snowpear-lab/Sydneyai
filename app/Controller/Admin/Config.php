<?php
declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\Base\View\Manage;
use App\Interceptor\ManageSession;
use App\Interceptor\Owner;
use App\Service\FeishuOrder;
use App\Util\CallbackIpWhitelist;
use App\Util\Client;
use App\Util\Theme;
use Kernel\Annotation\Interceptor;
use Kernel\Exception\JSONException;
use Kernel\Exception\RuntimeException;
use Kernel\Exception\ViewException;

#[Interceptor(ManageSession::class)]
class Config extends Manage
{
    private array $TOOLBAR = [
        ["name" => '🤡 基本设置', "url" => "/admin/config/index"],
        ["name" => "👹 短信设置", "url" => "/admin/config/sms"],
        ["name" => "👺 邮箱设置", "url" => "/admin/config/email"],
        ["name" => "飞书订单通知", "url" => "/admin/config/feishu"],
        ["name" => "🛡️ 其他设置", "url" => "/admin/config/other"],
        ["name" => "🔐 安全设置", "url" => "/admin/config/security"],
    ];

    public function __construct()
    {
        $this->TOOLBAR = array_merge($this->TOOLBAR, (array)hook(\App\Consts\Hook::ADMIN_VIEW_CONFIG_TOOLBAR));
    }

    public function index(): string
    {
        $modes = Client::HEADERS;

        foreach (array_keys($modes) as $i) {
            $ip = Client::getIp($i);
            $modes[$i] = $modes[$i] . " - " . ($ip ?: "此模式不适用");
        }

        $themes = Theme::getThemes();
        $cacheFile = BASE_PATH . "/runtime/plugin/store.cache";

        if (file_exists($cacheFile)) {
            $appStore = (array)json_decode((string)file_get_contents($cacheFile), true) ?: [];
            foreach ($themes as &$theme) {
                $key = $theme['info']['KEY'];

                if (isset($appStore[$key])) {
                    $plugin = $appStore[$key];

                    if (!empty($plugin['icon'])) {
                        $theme['icon'] = \App\Service\App::APP_URL . '/' . ltrim((string)$plugin['icon'], '/');
                    }
                    if ($theme['info']['VERSION'] !== $plugin['version']) {
                        $theme['have_update'] = true;
                        $theme['update_content'] = $plugin['update_content'];
                        $theme['update_version'] = $plugin['version'];

                        $theme['plugin_id'] = $plugin['id'] ?? 0;
                        $theme['plugin_type'] = $plugin['type'] ?? 2;
                    }
                }
            }
        }

        $themesJson = json_encode(
            $themes,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $this->render("网站设置", "Config/Setting.html", [
            "toolbar" => $this->TOOLBAR,
            "themes" => $themes,
            "themes_json" => is_string($themesJson) ? $themesJson : '[]',
            "user_center_mobile_theme" => \App\Model\Config::get("user_center_mobile_theme") ?: "0",
        ]);
    }

    public function sms(): string
    {
        $smsConfig = json_decode(\App\Model\Config::get("sms_config"), true);
        $smsConfig = is_array($smsConfig) ? $smsConfig : [];
        foreach (['accessKeyId', 'accessKeySecret', 'tencentSecretId', 'tencentSecretKey', 'dxbao_password'] as $key) {
            unset($smsConfig[$key]);
        }
        return $this->render("短信设置", "Config/Sms.html", ["toolbar" => $this->TOOLBAR, "sms" => $smsConfig]);
    }

    public function email(): string
    {
        $emailConfig = json_decode(\App\Model\Config::get("email_config"), true);
        $emailConfig = is_array($emailConfig) ? $emailConfig : [];
        unset($emailConfig['password']);
        return $this->render("邮箱设置", "Config/Email.html", ["toolbar" => $this->TOOLBAR, "email" => $emailConfig]);
    }

    public function security(): string
    {
        $modes = Client::HEADERS;
        foreach (array_keys($modes) as $i) {
            $ip = Client::getIp($i);
            $modes[$i] = $modes[$i] . " - " . ($ip ?: "此模式不适用");
        }

        $cspAllow = [];
        foreach (\App\Util\Csp::KINDS as $kind => $spec) {
            foreach (\App\Util\Csp::allowList($kind) as $src) {
                $cspAllow[] = [
                    'source' => $src,
                    'kind' => $kind,
                    'label' => $spec['label'],
                    //只填到域名的条目范围最大，界面上要标出来
                    'broad' => $kind === 'script' && !str_contains(preg_replace('#^https?://#', '', $src) ?? $src, '/'),
                ];
            }
        }

        return $this->render("安全设置", "Config/Security.html", [
            "toolbar" => $this->TOOLBAR,
            "ip_get_mode" => $modes,
            "ip_mode" => Client::getClientMode(),
            "trusted_proxy_ips" => Client::getTrustedProxyConfig(),
            "link_domain_auto" => implode('、', \App\Util\LinkDomainGuard::allowList()),
            "admin_entrance" => (string)\App\Model\Config::get('admin_entrance'),
            "request_log_key" => \App\Util\RequestLogCrypto::keyB64(),
            "request_log_summary" => \Kernel\Util\RequestLogger::summary(),
            "csp_summary" => \App\Util\Csp::summary(),
            "csp_violations" => \App\Util\Csp::violations(30),
            "csp_allow" => $cspAllow,
        ]);
    }

    #[Interceptor(Owner::class)]
    public function feishu(): string
    {
        $settings = FeishuOrder::settings();
        return $this->render('飞书订单通知', 'Config/Feishu.html', [
            'toolbar' => $this->TOOLBAR,
            'feishu' => [
                'enabled' => $settings['enabled'], 'app_id' => $settings['app_id'], 'chat_id' => $settings['chat_id'],
                'operators' => implode("\n", $settings['operators']),
                'allow_all_members' => $settings['allow_all_members'] === true,
                'has_app_secret' => $settings['app_secret'] !== '',
                'has_encrypt_key' => $settings['encrypt_key'] !== '',
                'has_verification_token' => $settings['verification_token'] !== '',
            ],
        ]);
    }

    public function other(): string
    {
        $category = \App\Model\Category::query()->where("status", 1)->where("owner", 0)->get();
        return $this->render("其他设置", "Config/Other.html", [
            "toolbar" => $this->TOOLBAR,
            "category" => $category->toArray(),
            "config" => [
                CallbackIpWhitelist::ENABLED_CONFIG => \App\Model\Config::get(CallbackIpWhitelist::ENABLED_CONFIG),
                CallbackIpWhitelist::RULES_CONFIG => \App\Model\Config::get(CallbackIpWhitelist::RULES_CONFIG),
            ],
        ]);
    }

    public function promotion(): string
    {
        return $this->render("推广返佣", "Config/Promotion.html");
    }

    public function salesTicker(): string
    {
        $orders = \App\Model\Order::query()
            ->with(['commodity' => fn($query) => $query->select(['id', 'name'])])
            ->whereHas('commodity', fn($query) => $query->where('status', 1)->where('hide', 0))
            ->where('status', 1)->unrefunded()
            ->where('pay_time', '>=', date('Y-m-d H:i:s', time() - 86400))
            ->where(fn($query) => $query->whereNull('substation_user_id')->orWhere('substation_user_id', 0))
            ->orderBy('pay_time', 'desc')->orderBy('id', 'desc')->limit(100)
            ->get(['id', 'commodity_id', 'trade_no', 'amount', 'pay_time']);
        $recentOrders = [];
        foreach ($orders as $order) {
            if (!$order->commodity) {
                continue;
            }
            $tradeNo = (string)$order->trade_no;
            $recentOrders[] = [
                'id' => $order->id,
                'name' => strip_tags((string)$order->commodity->name),
                'trade_no' => substr($tradeNo, 0, 4) . '****' . substr($tradeNo, -4),
                'amount' => number_format((float)$order->amount, 2, '.', ''),
                'pay_time' => $order->pay_time,
            ];
        }
        return $this->render('成交卡片', 'Config/SalesTicker.html', [
            'sales_settings_json' => json_encode(\App\Util\SalesTicker::settings(), JSON_UNESCAPED_UNICODE),
            'sales_orders' => $recentOrders,
        ]);
    }

    public function agentBenefits(): string
    {
        return $this->render("代理权益", "Config/AgentBenefits.html", [
            'agent_groups' => \App\Util\AgentBenefits::groups(),
            'agent_fields' => \App\Util\AgentBenefits::fields(),
            'agent_values' => \App\Util\AgentBenefits::values(),
            'agent_levels' => \App\Model\BusinessLevel::query()->orderBy('price')->get()->toArray(),
            'agent_benefit_items' => [
                ['price', 'sell'],
                ['commission', 'hub'],
                ['domain', 'language'],
                ['supplier', 'inventory_2'],
                ['fee', 'receipt_long'],
            ],
        ]);
    }
}
