<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

require_once __DIR__ . '/Core.php';

/**
 * 基于Mirai 未来主题的拼团活动插件
 *
 * @package MiraiGroupbuy
 * @author 苏酷伊Sukuy
 * @version 1.0.0
 * @link https://www.sukuy.com
 */
class MiraiGroupbuy_Plugin implements Typecho_Plugin_Interface
{
    const ROUTE_PAGE   = 'mirai_groupbuy';
    const ROUTE_API    = 'mirai_groupbuy_api';
    const MENU_NAME    = '拼团活动';
    const PANEL_CONFIG = 'MiraiGroupbuy/panel-config.php';
    const PANEL_ORDERS = 'MiraiGroupbuy/panel-orders.php';
    const ACTION_NAME  = 'mirai-groupbuy';

    const PAY_APIS = [
        'pay_notify', 'pay_return', 'pay_query_order',
        'epay_notify', 'epay_return',
        'xunhupay_notify', 'xunhupay_return',
        'wechatpay_notify', 'wechatpay_return',
    ];

    public static function activate()
    {
        self::cleanupRegistration();

        Helper::addRoute(self::ROUTE_API, '/groupbuy/api', 'MiraiGroupbuy_Api', 'render');
        Helper::addRoute(self::ROUTE_PAGE, '/groupbuy', 'Widget_Archive', 'render');

        $menu = Helper::addMenu(self::MENU_NAME);
        Helper::addPanel($menu, self::PANEL_CONFIG, '拼团配置', '配置团型价格、有效期与通知', 'administrator');
        Helper::addPanel($menu, self::PANEL_ORDERS, '拼团订单', '查看成团订单与开通状态', 'administrator');
        Helper::addAction(self::ACTION_NAME, 'MiraiGroupbuy_Action');

        return _t('Mirai 拼团活动插件已激活，前台地址：%s/groupbuy', rtrim(Typecho_Common::url('/', Helper::options()->siteUrl), '/'));
    }

    public static function deactivate()
    {
        self::cleanupRegistration();
    }

    private static function cleanupRegistration()
    {
        try {
            Helper::removeRoute(self::ROUTE_PAGE);
            Helper::removeRoute(self::ROUTE_API);
        } catch (Throwable $e) {
        }

        try {
            Helper::removeAction(self::ACTION_NAME);
        } catch (Throwable $e) {
        }

        try {
            $panelTable = Helper::options()->panelTable;
            if (empty($panelTable) || !is_array($panelTable)) {
                return;
            }

            $changed = false;
            $encodedConfig = urlencode(self::PANEL_CONFIG);
            $encodedOrders = urlencode(self::PANEL_ORDERS);

            if (!empty($panelTable['child']) && is_array($panelTable['child'])) {
                foreach ($panelTable['child'] as $menuIndex => $panels) {
                    if (empty($panels) || !is_array($panels)) {
                        continue;
                    }
                    $kept = [];
                    foreach ($panels as $panel) {
                        if (isset($panel[2]) && in_array($panel[2], ['extending.php?panel=' . $encodedConfig, 'extending.php?panel=' . $encodedOrders], true)) {
                            $changed = true;
                            continue;
                        }
                        $kept[] = $panel;
                    }
                    $panelTable['child'][$menuIndex] = $kept;
                }
            }

            if (!empty($panelTable['file']) && is_array($panelTable['file'])) {
                $files = [];
                foreach ($panelTable['file'] as $file) {
                    if (in_array($file, [$encodedConfig, $encodedOrders], true)) {
                        $changed = true;
                        continue;
                    }
                    $files[] = $file;
                }
                $panelTable['file'] = $files;
            }

            if (!empty($panelTable['parent']) && is_array($panelTable['parent'])) {
                $parents = [];
                foreach ($panelTable['parent'] as $key => $name) {
                    if ($name === self::MENU_NAME) {
                        $changed = true;
                        continue;
                    }
                    $parents[$key] = $name;
                }
                $panelTable['parent'] = $parents;
            }

            if ($changed) {
                Helper::setOption('panelTable', $panelTable);
            }
        } catch (Throwable $e) {
            error_log('[MiraiGroupbuy] cleanupRegistration failed: ' . $e->getMessage());
        }
    }

    public static function config(Typecho_Widget_Helper_Form $form) {}

    public static function personalConfig(Typecho_Widget_Helper_Form $form) {}

    public static function archiveHandle($type, $archive, $select)
    {
        if ($type !== self::ROUTE_PAGE) {
            return false;
        }

        MiraiGroupbuy_Core::loadThemeFunctions();

        $archive->setArchiveType('groupbuy');
        $archive->setArchiveTitle(MiraiGroupbuy_Core::getConfig()['title']);
        $archive->hideThemeSidebar = true;

        $themeDir = rtrim(str_replace('\\', '/', (string)$archive->getThemeDir()), '/');
        $rootDir = rtrim(str_replace('\\', '/', __TYPECHO_ROOT_DIR__), '/');
        $ups = '';
        if (strpos($themeDir . '/', $rootDir . '/') === 0) {

            $ups = str_repeat('../', count(array_filter(explode('/', trim(substr($themeDir, strlen($rootDir)), '/')))));
        } else {
            $ups = '../../';
        }
        $pluginRel = ltrim(str_replace('\\', '/', substr(__DIR__, strlen($rootDir))), '/');
        $archive->setThemeFile($ups . $pluginRel . '/views/page.php');

        return true;
    }

    public static function interceptIndexBegin()
    {
        $request = Typecho_Request::getInstance();

        $api = (string)$request->get('mirai_api', '');
        if ($api !== '' && in_array($api, self::PAY_APIS, true)) {
            self::keepPayableOrder($request);
            register_shutdown_function(function () {
                MiraiGroupbuy_Core::loadThemeFunctions();
                MiraiGroupbuy_Core::reconcile();
            });
            return;
        }

        if ($api === 'pay_mark_pending' || $api === 'pay_delete_order') {
            self::guardThemeOrderApi($api, (string)$request->get('order_no', ''));
        }
    }

    private static function keepPayableOrder($request)
    {
        $orderNo = '';
        foreach (['order_no', 'out_trade_no', 'outTradeNo'] as $key) {
            $value = trim((string)$request->get($key, ''));
            if ($value !== '' && preg_match('/^[A-Za-z0-9_-]{6,64}$/', $value)) {
                $orderNo = $value;
                break;
            }
        }
        if ($orderNo === '' || !MiraiGroupbuy_Core::loadThemeFunctions()) {
            return;
        }
        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== MiraiGroupbuy_Core::ORDER_TYPE) {
            return;
        }
        MiraiGroupbuy_Core::keepOrderPayable($order);
    }

    private static function guardThemeOrderApi($api, $orderNo)
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }

        if ($orderNo === '' || !MiraiGroupbuy_Core::loadThemeFunctions()) {
            return;
        }
        if (!Mirai_payValidOrderNo($orderNo)) {
            return;
        }

        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== MiraiGroupbuy_Core::ORDER_TYPE) {
            return;
        }

        $payload = null;
        if ($api === 'pay_mark_pending') {
            $payload = ['code' => -1, 'msg' => '拼团订单不支持重新激活，请回到拼团页面重新下单', 'success' => false];
        } else {
            $gb = MiraiGroupbuy_Core::orderGbMeta($order);
            $gbStatus = isset($gb['status']) ? (string)$gb['status'] : 'joined';
            if ($order['status'] === 'paid' || $gbStatus === 'refunded' || $gbStatus === 'success') {
                $payload = ['code' => -1, 'msg' => '拼团订单已产生资金流水，不能删除', 'success' => false];
            }
        }

        if ($payload !== null) {
            echo json_encode($payload, JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

Typecho_Plugin::factory('Widget_Archive')->handle = array('MiraiGroupbuy_Plugin', 'archiveHandle');
Typecho_Plugin::factory('index.php')->begin = array('MiraiGroupbuy_Plugin', 'interceptIndexBegin');
