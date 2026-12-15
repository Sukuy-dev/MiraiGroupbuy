<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

class MiraiGroupbuy_Core
{
    const CONFIG_KEY = 'mirai_groupbuy_config';
    const ORDER_TYPE = 'groupbuy';

    const MAX_PENDING_PER_USER = 5;

    private static $configCache = null;
    private static $themeLoaded = false;
    private static $ordersCache = null;
    private static $reconciled = false;

    public static function loadThemeFunctions()
    {
        if (self::$themeLoaded) {
            return true;
        }
        if (!function_exists('Mirai_payCreateOrder')) {
            $functionsFile = self::themeDir() . '/common/functions.php';
            if (!is_file($functionsFile)) {
                self::$themeLoaded = true;
                return false;
            }
            require_once $functionsFile;
        }
        self::$themeLoaded = true;
        return function_exists('Mirai_payCreateOrder');
    }

    public static function themeDir()
    {
        $options = Typecho_Widget::widget('Widget_Options');
        return __TYPECHO_ROOT_DIR__ . '/usr/themes/' . $options->theme;
    }

    public static function assetsUrl()
    {
        $options = Typecho_Widget::widget('Widget_Options');
        return rtrim(Typecho_Common::url(trim(__TYPECHO_PLUGIN_DIR__, '/') . '/MiraiGroupbuy/assets', $options->index), '/');
    }

    public static function defaultConfig()
    {
        return [
            'enabled'      => '0',
            'title'        => 'Mirai 未来主题 · 拼团特惠',
            'subtitle'     => '邀请好友一起拼团，价格更低，开通更快',
            'product_name' => 'Mirai 未来主题开通许可',
            'expire_hours' => 24,
            'notify_email' => '1',
            'tiers'        => [
                ['size' => 2, 'price' => '79.90'],
                ['size' => 3, 'price' => '58.80'],
            ],
        ];
    }

    public static function getConfig()
    {
        if (self::$configCache !== null) {
            return self::$configCache;
        }

        $cfg = self::defaultConfig();
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $key = self::CONFIG_KEY;
            $raw = isset($options->$key) ? $options->$key : '';
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $cfg = array_merge($cfg, $decoded);
                }
            } elseif (is_array($raw)) {
                $cfg = array_merge($cfg, $raw);
            }
        } catch (Throwable $e) {
        }

        self::$configCache = self::normalizeConfig($cfg);
        return self::$configCache;
    }

    private static function normalizeConfig($cfg)
    {
        $enabled = $cfg['enabled'] ?? '0';
        $cfg['enabled'] = ($enabled === '1' || $enabled === 1 || $enabled === true) ? '1' : '0';
        $cfg['notify_email'] = (!empty($cfg['notify_email']) && $cfg['notify_email'] !== '0') ? '1' : '0';
        $cfg['title'] = trim((string)($cfg['title'] ?? ''));
        $cfg['subtitle'] = trim((string)($cfg['subtitle'] ?? ''));
        $cfg['product_name'] = trim((string)($cfg['product_name'] ?? ''));
        $cfg['expire_hours'] = max(1, min(720, (int)($cfg['expire_hours'] ?? 24)));

        $tiers = [];
        $seen = [];
        if (isset($cfg['tiers']) && is_array($cfg['tiers'])) {
            foreach ($cfg['tiers'] as $tier) {
                $size = (int)($tier['size'] ?? 0);
                $price = round((float)($tier['price'] ?? 0), 2);
                if ($size < 2 || $size > 99 || $price <= 0 || isset($seen[$size])) {
                    continue;
                }
                $seen[$size] = true;
                $tiers[] = ['size' => $size, 'price' => number_format($price, 2, '.', '')];
            }
        }
        if (empty($tiers)) {
            $tiers = self::defaultConfig()['tiers'];
        }
        usort($tiers, function ($a, $b) {
            return (int)$a['size'] - (int)$b['size'];
        });
        $cfg['tiers'] = $tiers;

        if ($cfg['title'] === '') {
            $cfg['title'] = self::defaultConfig()['title'];
        }
        if ($cfg['product_name'] === '') {
            $cfg['product_name'] = self::defaultConfig()['product_name'];
        }
        return $cfg;
    }

    public static function saveConfig($cfg)
    {
        if (!is_array($cfg)) {
            return false;
        }
        $merged = self::normalizeConfig(array_merge(self::defaultConfig(), $cfg));

        try {
            $db = Typecho_Db::get();
            $json = json_encode($merged, JSON_UNESCAPED_UNICODE);
            $exists = $db->fetchRow(
                $db->select('name')->from('table.options')
                    ->where('name = ?', self::CONFIG_KEY)
                    ->where('user = ?', 0)
                    ->limit(1)
            );
            if ($exists) {
                $db->query(
                    $db->update('table.options')->rows(['value' => $json])
                        ->where('name = ?', self::CONFIG_KEY)
                        ->where('user = ?', 0)
                );
            } else {
                $db->query(
                    $db->insert('table.options')->rows([
                        'name'  => self::CONFIG_KEY,
                        'user'  => 0,
                        'value' => $json,
                    ])
                );
            }
        } catch (Throwable $e) {
            return false;
        }

        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $key = self::CONFIG_KEY;
            $options->$key = $json;
        } catch (Throwable $e) {
        }

        self::$configCache = $merged;
        return true;
    }

    public static function isEnabled()
    {
        $cfg = self::getConfig();
        return $cfg['enabled'] === '1';
    }

    public static function getTiers()
    {
        return self::getConfig()['tiers'];
    }

    public static function getTier($size)
    {
        foreach (self::getTiers() as $tier) {
            if ((int)$tier['size'] === (int)$size) {
                return $tier;
            }
        }
        return null;
    }

    public static function orderGbMeta($order)
    {
        if (!is_array($order) || !function_exists('Mirai_payOrderMeta')) {
            return [];
        }
        $meta = Mirai_payOrderMeta($order);
        return (isset($meta['gb']) && is_array($meta['gb'])) ? $meta['gb'] : [];
    }

    public static function keepOrderPayable($order)
    {
        if (!is_array($order) || (string)($order['status'] ?? '') !== 'pending') {
            return false;
        }
        if (!function_exists('Mirai_payIsOrderExpired') || !Mirai_payIsOrderExpired($order)) {
            return false;
        }
        $gb = self::orderGbMeta($order);
        $groupId = self::normalizeGroupId($gb['group_id'] ?? '');
        if ($groupId === '') {
            return false;
        }
        $leader = self::getLeader($groupId);
        if (!$leader || self::isGroupExpired($leader)) {
            return false;
        }
        $size = (int)($gb['size'] ?? 0);
        if ($size > 0 && self::countReservedMembers($groupId) > $size) {
            return false;
        }
        try {
            $db = Typecho_Db::get();
            $db->query(
                $db->update(Mirai_payTable('orders'))
                    ->rows(['created' => time()])
                    ->where('order_no = ?', $order['order_no'])
                    ->where('status = ?', 'pending')
            );
            self::invalidateOrders();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function gbStatus($order)
    {
        $gb = self::orderGbMeta($order);
        return isset($gb['status']) ? (string)$gb['status'] : 'joined';
    }

    public static function setGbMeta($orderNo, $gbMerge)
    {
        $order = Mirai_payGetOrder($orderNo);
        if (!$order) {
            return false;
        }
        $meta = Mirai_payOrderMeta($order);
        if (!isset($meta['gb']) || !is_array($meta['gb'])) {
            $meta['gb'] = [];
        }
        $meta['gb'] = array_merge($meta['gb'], $gbMerge);
        try {
            $db = Typecho_Db::get();
            $db->query(
                $db->update(Mirai_payTable('orders'))
                    ->rows(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)])
                    ->where('order_no = ?', $orderNo)
            );
            self::invalidateOrders();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function updateOrderStatus($orderNo, $from, $to)
    {
        try {
            $db = Typecho_Db::get();
            $result = $db->query(
                $db->update(Mirai_payTable('orders'))
                    ->rows(['status' => $to])
                    ->where('order_no = ?', $orderNo)
                    ->where('status = ?', $from)
            );
            self::invalidateOrders();
            return (bool)$result;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function invalidateOrders()
    {
        self::$ordersCache = null;
    }

    public static function getGroupbuyOrders($force = false)
    {
        if (!$force && self::$ordersCache !== null) {
            return self::$ordersCache;
        }
        try {
            $db = Typecho_Db::get();
            self::$ordersCache = $db->fetchAll(
                $db->select()->from(Mirai_payTable('orders'))
                    ->where('order_type = ?', self::ORDER_TYPE)
                    ->order('id', Typecho_Db::SORT_ASC)
            );
        } catch (Throwable $e) {
            self::$ordersCache = [];
        }
        return self::$ordersCache;
    }

    public static function getGroupOrders($groupId)
    {
        $out = [];
        foreach (self::getGroupbuyOrders() as $order) {
            $gb = self::orderGbMeta($order);
            if (isset($gb['group_id']) && $gb['group_id'] === $groupId) {
                $out[] = $order;
            }
        }
        return $out;
    }

    public static function getLeader($groupId)
    {
        foreach (self::getGroupOrders($groupId) as $order) {
            $gb = self::orderGbMeta($order);
            if (($gb['role'] ?? '') === 'leader') {
                return $order;
            }
        }
        return null;
    }

    public static function getGroupPaidMembers($groupId)
    {
        $out = [];
        foreach (self::getGroupOrders($groupId) as $order) {
            if ($order['status'] !== 'paid') {
                continue;
            }
            if (in_array(self::gbStatus($order), ['joined', 'success'], true)) {
                $out[] = $order;
            }
        }

        usort($out, function ($a, $b) {
            $ta = (int)($a['paid_at'] ?? 0);
            $tb = (int)($b['paid_at'] ?? 0);
            if ($ta === $tb) {
                return (int)$a['id'] <=> (int)$b['id'];
            }
            return $ta <=> $tb;
        });
        return $out;
    }

    public static function getGroupPendingMembers($groupId)
    {
        $out = [];
        foreach (self::getGroupOrders($groupId) as $order) {
            if ($order['status'] !== 'pending' || Mirai_payIsOrderExpired($order)) {
                continue;
            }
            if (self::gbStatus($order) === 'joined') {
                $out[] = $order;
            }
        }
        return $out;
    }

    public static function countReservedMembers($groupId)
    {
        return count(self::getGroupPaidMembers($groupId)) + count(self::getGroupPendingMembers($groupId));
    }

    private static function groupExpireSeconds($leader, $leaderGb = null)
    {
        $gb = $leaderGb !== null ? $leaderGb : self::orderGbMeta($leader);
        $hours = (int)($gb['expire_hours'] ?? 0);
        if ($hours <= 0) {
            $hours = (int)self::getConfig()['expire_hours'];
        }
        return max(1, $hours) * 3600;
    }

    public static function groupStartAt($leader)
    {
        $start = (int)($leader['paid_at'] ?? 0);
        if ($start <= 0) {
            $start = (int)($leader['created'] ?? 0);
        }
        return $start;
    }

    public static function isGroupExpired($leader)
    {
        if (!$leader) {
            return true;
        }
        $start = self::groupStartAt($leader);
        if ($start <= 0) {
            return true;
        }
        return (time() - $start) > self::groupExpireSeconds($leader);
    }

    public static function userHasActiveOrderInGroup($uid, $groupId)
    {
        $uid = (int)$uid;
        if ($uid <= 0) {
            return false;
        }
        foreach (self::getGroupOrders($groupId) as $order) {
            if ((int)$order['uid'] !== $uid || !in_array($order['status'], ['pending', 'paid'], true)) {
                continue;
            }
            if ($order['status'] === 'pending' && Mirai_payIsOrderExpired($order)) {
                continue;
            }
            if (in_array(self::gbStatus($order), ['joined', 'success'], true)) {
                return true;
            }
        }
        return false;
    }

    public static function userPendingCount($uid)
    {
        $uid = (int)$uid;
        if ($uid <= 0) {
            return 0;
        }
        $count = 0;
        foreach (self::getGroupbuyOrders() as $order) {
            if ((int)$order['uid'] !== $uid || $order['status'] !== 'pending') {
                continue;
            }
            if (Mirai_payIsOrderExpired($order)) {
                continue;
            }
            $count++;
        }
        return $count;
    }

    private static function orderHoldsResource($order)
    {
        if (self::gbStatus($order) === 'refunded') {
            return false;
        }
        if ($order['status'] === 'closed') {
            return false;
        }
        if ($order['status'] === 'pending' && Mirai_payIsOrderExpired($order)) {
            return false;
        }
        return true;
    }

    public static function isDomainInUse($domain, $excludeOrderNo = '')
    {
        foreach (self::getGroupbuyOrders() as $order) {
            if ($excludeOrderNo !== '' && $order['order_no'] === $excludeOrderNo) {
                continue;
            }
            $gb = self::orderGbMeta($order);
            if (($gb['domain'] ?? '') !== $domain || !self::orderHoldsResource($order)) {
                continue;
            }
            return true;
        }
        return false;
    }

    public static function isQqInGroup($groupId, $qq)
    {
        foreach (self::getGroupOrders($groupId) as $order) {
            $gb = self::orderGbMeta($order);
            if (($gb['qq'] ?? '') !== $qq || !self::orderHoldsResource($order)) {
                continue;
            }
            return true;
        }
        return false;
    }

    private static function doCreateOrder($uid, $size, $price, $qq, $domain, $role, $groupId, $paymentMethod)
    {
        $cfg = self::getConfig();
        $meta = [
            'ip'    => Mirai_getClientIp(),
            'title' => '拼团-' . $size . '人团',
            'gb'    => [
                'group_id'        => $groupId,
                'role'            => $role,
                'size'            => (int)$size,
                'price'           => number_format($price, 2, '.', ''),
                'qq'              => $qq,
                'domain'          => $domain,
                'status'          => 'joined',
                'success_emailed' => 0,
                'fail_emailed'    => 0,
                'fulfilled'       => 0,
                'expire_hours'    => (int)$cfg['expire_hours'],
                'created'         => time(),
            ],
        ];
        $orderNo = Mirai_payCreateOrder([
            'uid'            => $uid,
            'cid'            => 0,
            'author_id'      => 0,
            'order_type'     => self::ORDER_TYPE,
            'product_title'  => $cfg['product_name'] . ' - ' . $size . '人团',
            'payment_method' => $paymentMethod,
            'amount'         => $price,
            'ip_address'     => Mirai_getClientIp(),
            'meta'           => $meta,
        ]);
        self::invalidateOrders();
        return $orderNo;
    }

    public static function createOrder($uid, $size, $qq, $domain, $groupId, $paymentMethod)
    {
        self::loadThemeFunctions();

        if ($uid <= 0) {
            return ['success' => false, 'msg' => '请先登录', 'need_login' => true];
        }
        if (!self::isEnabled()) {
            return ['success' => false, 'msg' => '拼团活动未开启'];
        }
        if (function_exists('Mirai_payAutoExpireOrders')) {
            Mirai_payAutoExpireOrders();
        }

        $size = (int)$size;
        $tier = self::getTier($size);
        if (!$tier) {
            return ['success' => false, 'msg' => '团规模无效'];
        }
        $price = (float)$tier['price'];
        if ($price <= 0) {
            return ['success' => false, 'msg' => '价格配置错误'];
        }

        $qq = self::normalizeQq($qq);
        if ($qq === '') {
            return ['success' => false, 'msg' => 'QQ 号码格式不正确'];
        }

        $domain = self::normalizeDomain($domain);
        if ($domain === '') {
            return ['success' => false, 'msg' => '域名格式不正确（例如 example.com，不含 http）'];
        }

        if (!in_array($paymentMethod, Mirai_payMethods(), true)) {
            return ['success' => false, 'msg' => '支付方式不可用'];
        }

        $rawGroupId = trim((string)$groupId);
        $groupId = self::normalizeGroupId($rawGroupId);
        if ($rawGroupId !== '' && ($groupId === '' || $groupId !== $rawGroupId)) {
            return ['success' => false, 'msg' => '团号格式不正确'];
        }

        if (self::userPendingCount($uid) >= self::MAX_PENDING_PER_USER) {
            return ['success' => false, 'msg' => '你有过多未支付的拼团订单，请先完成支付或等待其关闭'];
        }

        $role = 'leader';
        $orderNo = '';
        $domainLock = 'mirai_gb_dom_' . md5($domain);

        if ($groupId !== '') {
            if (!Mirai_payAcquireLock($domainLock, 5)) {
                return ['success' => false, 'msg' => '系统繁忙，请稍后重试'];
            }
            try {
                self::reconcileGroup($groupId);

                $leader = self::getLeader($groupId);
                if (!$leader) {
                    return ['success' => false, 'msg' => '拼团不存在或已失效'];
                }
                if ($leader['status'] !== 'paid') {
                    return ['success' => false, 'msg' => '该团尚未开启，请等待团长完成支付'];
                }

                $leaderGb = self::orderGbMeta($leader);
                if ((int)($leaderGb['size'] ?? 0) !== $size) {
                    return ['success' => false, 'msg' => '团规模不一致'];
                }
                $leaderPrice = round((float)($leaderGb['price'] ?? 0), 2);
                if ($leaderPrice > 0) {
                    $price = $leaderPrice;
                }
                if (self::gbStatus($leader) === 'success') {
                    return ['success' => false, 'msg' => '该团已成团'];
                }
                if (self::isGroupExpired($leader)) {
                    return ['success' => false, 'msg' => '该团已过期'];
                }
                if (self::userHasActiveOrderInGroup($uid, $groupId)) {
                    return ['success' => false, 'msg' => '你已参与该团，请勿重复参团'];
                }
                if (self::isQqInGroup($groupId, $qq)) {
                    return ['success' => false, 'msg' => '该 QQ 已在本团中'];
                }
                if (self::isDomainInUse($domain)) {
                    return ['success' => false, 'msg' => '该域名已被其他拼团占用'];
                }

                $lock = 'mirai_gb_' . $groupId;
                if (!Mirai_payAcquireLock($lock, 10)) {
                    return ['success' => false, 'msg' => '系统繁忙，请稍后重试'];
                }
                try {
                    self::invalidateOrders();
                    if (self::countReservedMembers($groupId) >= $size) {
                        return ['success' => false, 'msg' => '该团已满员'];
                    }
                    if (self::userHasActiveOrderInGroup($uid, $groupId)) {
                        return ['success' => false, 'msg' => '你已参与该团，请勿重复参团'];
                    }
                    if (self::isQqInGroup($groupId, $qq)) {
                        return ['success' => false, 'msg' => '该 QQ 已在本团中'];
                    }
                    if (self::isDomainInUse($domain)) {
                        return ['success' => false, 'msg' => '该域名已被其他拼团占用'];
                    }
                    $role = 'member';
                    $orderNo = self::doCreateOrder($uid, $size, $price, $qq, $domain, $role, $groupId, $paymentMethod);
                } finally {
                    Mirai_payReleaseLock($lock);
                }
            } finally {
                Mirai_payReleaseLock($domainLock);
            }
        } else {
            if (!Mirai_payAcquireLock($domainLock, 5)) {
                return ['success' => false, 'msg' => '系统繁忙，请稍后重试'];
            }
            try {
                if (self::isDomainInUse($domain)) {
                    return ['success' => false, 'msg' => '该域名已有进行中的拼团'];
                }
                $orderNo = self::doCreateOrder($uid, $size, $price, $qq, $domain, 'leader', '', $paymentMethod);
                if ($orderNo !== '' && !self::setGbMeta($orderNo, ['group_id' => $orderNo])) {
                    self::closePendingOrder($orderNo);
                    $orderNo = '';
                }
            } finally {
                Mirai_payReleaseLock($domainLock);
            }
        }

        if ($orderNo === '') {
            return ['success' => false, 'msg' => '创建订单失败'];
        }

        return [
            'success'  => true,
            'msg'      => '订单创建成功',
            'order_no' => $orderNo,
            'group_id' => $role === 'leader' ? $orderNo : $groupId,
            'role'     => $role,
        ];
    }

    public static function resumeOrder($uid, $orderNo, $paymentMethod)
    {
        self::loadThemeFunctions();
        $uid = (int)$uid;
        $orderNo = trim((string)$orderNo);
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '请先登录', 'need_login' => true];
        }
        if ($orderNo === '' || !Mirai_payValidOrderNo($orderNo)) {
            return ['success' => false, 'msg' => '订单号格式不正确'];
        }
        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== self::ORDER_TYPE || (int)$order['uid'] !== $uid) {
            return ['success' => false, 'msg' => '订单不存在或无权操作'];
        }
        if ($order['status'] !== 'pending') {
            return ['success' => false, 'msg' => '订单状态已变更，请刷新页面'];
        }
        if (Mirai_payIsOrderExpired($order)) {
            self::closePendingOrder($orderNo);
            return ['success' => false, 'msg' => '订单已过期，请重新下单'];
        }
        if (!in_array($paymentMethod, Mirai_payMethods(), true)) {
            return ['success' => false, 'msg' => '支付方式不可用'];
        }
        return self::processPayment($orderNo, $paymentMethod);
    }

    public static function processPayment($orderNo, $paymentMethod)
    {
        self::loadThemeFunctions();

        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== self::ORDER_TYPE) {
            return ['success' => false, 'msg' => '订单不存在'];
        }
        if ($order['status'] !== 'pending') {
            return ['success' => false, 'msg' => '订单状态已变更，请刷新页面'];
        }

        $uid = (int)$order['uid'];
        $amount = (float)$order['amount'];

        if ($paymentMethod === 'balance') {
            $wallet = Mirai_payGetWallet($uid, true);
            if ((float)$wallet['balance'] < $amount) {
                self::closePendingOrder($orderNo);
                return ['success' => false, 'msg' => '余额不足，请先充值', 'need_recharge' => true];
            }
            if (!Mirai_payAdjustBalance($uid, -$amount, 'purchase', '拼团购买', $orderNo)) {
                self::closePendingOrder($orderNo);
                return ['success' => false, 'msg' => '扣款失败，请稍后重试'];
            }
            if (!Mirai_payMarkOrderPaid($orderNo)) {
                Mirai_payAdjustBalance($uid, $amount, 'refund', '支付回滚', $orderNo);
                self::closePendingOrder($orderNo);
                return ['success' => false, 'msg' => '支付处理失败，已退回余额，请稍后重试'];
            }
            self::invalidateOrders();
            self::onOrderPaid($orderNo);
            $group = self::orderGbMeta(Mirai_payGetOrder($orderNo));
            return [
                'success'  => true,
                'paid'     => true,
                'msg'      => '支付成功',
                'order_no' => $orderNo,
                'group_id' => $group['group_id'] ?? '',
            ];
        }

        $gateway = Mirai_payChannelGateway($paymentMethod);
        if ($gateway === '') {
            self::closePendingOrder($orderNo);
            return ['success' => false, 'msg' => '支付通道不可用'];
        }

        $paymentDir = self::themeDir() . '/common/payment/';
        $result = null;

        try {
            if ($gateway === 'epay') {
                require_once $paymentDir . 'epay/pay.php';
                if (function_exists('Mirai_epay_pay')) {
                    $result = Mirai_epay_pay($order, $paymentMethod);
                }
            } elseif ($gateway === 'f2fpay') {
                require_once $paymentDir . 'f2fpay/pay.php';
                if (function_exists('Mirai_f2fpay_pay')) {
                    $result = Mirai_f2fpay_pay($order);
                }
            } elseif ($gateway === 'xunhupay') {
                require_once $paymentDir . 'xunhupay/pay.php';
                if (function_exists('Mirai_xunhupay_pay')) {
                    $result = Mirai_xunhupay_pay($order, $paymentMethod);
                }
            } elseif ($gateway === 'wechatpay') {
                require_once $paymentDir . 'wechatpay/pay.php';
                if (function_exists('Mirai_wechatpay_pay')) {
                    $result = Mirai_wechatpay_pay($order, $paymentMethod);
                }
            } elseif ($gateway === 'alipay') {
                require_once $paymentDir . 'alipay/pay.php';
                if (function_exists('Mirai_alipay_pay')) {
                    $result = Mirai_alipay_pay($order);
                }
            }
        } catch (Throwable $e) {

            error_log('[MiraiGroupbuy] payment gateway error: ' . $e->getMessage());
            self::closePendingOrder($orderNo);
            return ['success' => false, 'msg' => '支付通道暂时不可用，请稍后重试或更换支付方式'];
        }

        if (!is_array($result) || empty($result['success'])) {
            self::closePendingOrder($orderNo);
            return ['success' => false, 'msg' => $result['message'] ?? '支付发起失败，请稍后重试'];
        }

        try {
            $queryToken = Mirai_api_payIssueQueryToken($orderNo);
            $response = Mirai_api_payBuildGatewayResponse($result, $orderNo, $queryToken, $order);
        } catch (Throwable $e) {
            error_log('[MiraiGroupbuy] payment response error: ' . $e->getMessage());
            self::closePendingOrder($orderNo);
            return ['success' => false, 'msg' => '支付发起失败，请稍后重试'];
        }
        if (empty($response['success'])) {
            self::closePendingOrder($orderNo);
            return $response;
        }
        $response['paid'] = false;
        $response['group_id'] = self::orderGbMeta($order)['group_id'] ?? '';
        $response['role'] = self::orderGbMeta($order)['role'] ?? '';
        return $response;
    }

    private static function closePendingOrder($orderNo)
    {
        self::updateOrderStatus($orderNo, 'pending', 'closed');
    }

    public static function onOrderPaid($orderNo)
    {
        self::loadThemeFunctions();
        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['status'] !== 'paid') {
            return;
        }
        $gb = self::orderGbMeta($order);
        if (empty($gb['group_id'])) {
            return;
        }
        self::reconcileGroup($gb['group_id']);
    }

    public static function reconcileGroup($groupId)
    {
        self::loadThemeFunctions();
        $groupId = self::normalizeGroupId($groupId);
        if ($groupId === '') {
            return;
        }

        $lock = 'mirai_gb_' . $groupId;
        if (!Mirai_payAcquireLock($lock, 10)) {
            return;
        }
        try {
            self::invalidateOrders();
            $leader = self::getLeader($groupId);
            if (!$leader) {
                return;
            }
            $leaderGb = self::orderGbMeta($leader);
            $size = (int)($leaderGb['size'] ?? 0);
            if ($size < 2) {
                return;
            }

            $members = self::getGroupPaidMembers($groupId);
            $groupSuccess = self::gbStatus($leader) === 'success';
            $full = count($members) >= $size;

            if ($groupSuccess || $full) {

                $keep = array_slice($members, 0, $size);
                $extra = array_slice($members, $size);
                self::markGroupSuccess($keep);
                if (!empty($extra)) {
                    self::refundGroup($extra, 'late');
                }
                self::closeExpiredPendingOrders($groupId);
                return;
            }

            if (self::isGroupExpired($leader)) {
                if (!empty($members)) {
                    self::refundGroup($members, 'expired');
                }
                self::closeExpiredPendingOrders($groupId);
            }
        } finally {
            Mirai_payReleaseLock($lock);
        }
    }

    public static function markGroupSuccess($members)
    {
        $notified = [];
        foreach ($members as $order) {
            if (self::gbStatus($order) === 'success') {
                continue;
            }
            $gb = self::orderGbMeta($order);
            if (empty($gb['success_emailed'])) {
                self::notifyResult($order, true);
            }
            self::setGbMeta($order['order_no'], [
                'status'          => 'success',
                'success_at'      => time(),
                'success_emailed' => 1,
            ]);
            $notified[] = $order;
        }
        if ($notified) {

            self::notifyAdminGroupSuccess($notified);
        }
    }

    public static function refundGroup($members, $reason = 'expired')
    {
        self::loadThemeFunctions();
        foreach ($members as $order) {
            if (self::gbStatus($order) === 'refunded') {
                continue;
            }

            $uid = (int)$order['uid'];
            $amount = (float)$order['amount'];
            if ($amount <= 0 || $uid <= 0) {
                continue;
            }

            if (!Mirai_payAdjustBalance($uid, $amount, 'refund', '拼团退款', $order['order_no'])) {
                error_log('[MiraiGroupbuy] refund failed: ' . $order['order_no']);
                continue;
            }

            self::updateOrderStatus($order['order_no'], 'paid', 'closed');

            $gb = self::orderGbMeta($order);
            if (empty($gb['fail_emailed'])) {
                self::notifyResult($order, false, $reason);
            }
            self::setGbMeta($order['order_no'], [
                'status'       => 'refunded',
                'refund_reason' => $reason,
                'refunded_at'  => time(),
                'fail_emailed' => 1,
            ]);
        }
    }

    public static function closeExpiredPendingOrders($groupId)
    {
        $changed = false;
        foreach (self::getGroupOrders($groupId) as $order) {
            if ($order['status'] !== 'pending' || !Mirai_payIsOrderExpired($order)) {
                continue;
            }
            if (self::updateOrderStatus($order['order_no'], 'pending', 'closed')) {
                $changed = true;
            }
        }
        if ($changed) {
            self::invalidateOrders();
        }
    }

    public static function reconcile()
    {
        self::loadThemeFunctions();
        if (self::$reconciled) {
            return;
        }
        self::$reconciled = true;

        if (function_exists('Mirai_payAutoExpireOrders')) {
            Mirai_payAutoExpireOrders();
        }

        self::invalidateOrders();
        $groupIds = [];
        foreach (self::getGroupbuyOrders() as $order) {
            $gb = self::orderGbMeta($order);
            if (!empty($gb['group_id'])) {
                $groupIds[$gb['group_id']] = true;
            }
        }
        foreach (array_keys($groupIds) as $groupId) {
            self::reconcileGroup($groupId);
        }
    }

    public static function reconcileThrottled($seconds = 300)
    {
        $stamp = __TYPECHO_ROOT_DIR__ . '/usr/uploads/mirai_groupbuy_reconcile.stamp';
        $stampDir = dirname($stamp);
        if (!is_dir($stampDir)) {
            @mkdir($stampDir, 0755, true);
        }
        $now = time();
        if (is_file($stamp) && ($now - (int)@filemtime($stamp)) < $seconds) {
            return;
        }
        @touch($stamp);
        self::reconcile();
    }

    public static function getUserMail($uid)
    {
        try {
            $db = Typecho_Db::get();
            $user = $db->fetchRow(
                $db->select('mail')->from('table.users')->where('uid = ?', (int)$uid)->limit(1)
            );
            return $user && !empty($user['mail']) ? (string)$user['mail'] : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function getNotifyMail($order)
    {
        $gb = self::orderGbMeta($order);
        $qq = self::normalizeQq($gb['qq'] ?? '');
        if ($qq !== '') {
            return $qq . '@qq.com';
        }
        return self::getUserMail((int)$order['uid']);
    }

    const OFFICIAL_URL = 'https://www.miraisea.com/groupbuy';
    const QQ_GROUP = '1095102565';
    const QQ_GROUP_URL = 'https://qm.qq.com/q/uBPADmPAQM';

    private static function notifyResult($order, $isSuccess, $reason = 'expired')
    {
        if (self::getConfig()['notify_email'] !== '1' || !function_exists('Mirai_sendMail')) {
            return false;
        }
        $mail = self::getNotifyMail($order);
        if ($mail === '') {
            return false;
        }
        $gb = self::orderGbMeta($order);
        $site = function_exists('Mirai_getSiteTitle') ? Mirai_getSiteTitle() : '站点';
        $size = (int)($gb['size'] ?? 0);
        $rows = [
            'QQ 号码' => (string)($gb['qq'] ?? ''),
            '站点域名' => (string)($gb['domain'] ?? ''),
            '团号'     => (string)($gb['group_id'] ?? ''),
        ];

        if ($isSuccess) {
            $options = Typecho_Widget::widget('Widget_Options');
            $progressUrl = Typecho_Common::url('/groupbuy', (string)$options->index);
            $groupId = self::normalizeGroupId($gb['group_id'] ?? '');
            if ($groupId !== '') {
                $progressUrl .= '?group=' . rawurlencode($groupId);
            }
            $progressUrl = htmlspecialchars($progressUrl, ENT_QUOTES, 'UTF-8');
            $officialUrl = htmlspecialchars(self::OFFICIAL_URL, ENT_QUOTES, 'UTF-8');
            $subject = '[' . $site . '] 拼团成功：' . $size . ' 人团已成团';
            $body = '<p style="margin:0 0 12px">恭喜，您参与的 <strong>' . $size . ' 人团</strong> 已成团！</p>'
                . self::mailTable($rows)
                . '<p style="margin:16px 0 8px"><strong>下一步：加入官方 QQ 群开通</strong></p>'
                . '<p style="margin:0 0 10px">请打开本次拼团的「拼团进度」，通过页面中的 QQ 群入口加入官方群（群号：<strong>' . self::QQ_GROUP . '</strong>），并联系群主或管理员开通主题许可。</p>'
                . '<p style="margin:0 0 14px"><a href="' . $progressUrl . '" style="display:inline-block;padding:9px 16px;border-radius:8px;background:#4f6ef7;color:#fff;text-decoration:none;font-weight:600">查看拼团进度并加入 QQ 群</a></p>'
                . '<div style="margin:0 0 14px;padding:10px 12px;border:1px solid #f3d19b;border-radius:8px;background:#fff8eb;color:#8a5300;font-size:13px"><strong>防诈骗提醒：</strong>请认准拼团进度页面提供的官方群入口，仅联系群主或管理员。勿轻信陌生私聊、转账要求，切勿泄露账号密码或短信验证码。</div>'
                . '<p style="margin:0;color:#666">如有疑问，请前往本次拼团活动官网 <a href="' . $officialUrl . '" style="color:#4f6ef7">' . $officialUrl . '</a> 查阅。</p>';
        } elseif ($reason === 'late') {
            $subject = '[' . $site . '] 拼团已满员，付款已退回';
            $body = '<p style="margin:0 0 12px">很遗憾，您参与的 <strong>' . $size . ' 人团</strong> 在您完成付款前已经成团满员。</p>'
                . self::mailTable($rows)
                . '<p style="margin:16px 0 0">本次付款已退回您的账户余额（可随时提现）。您可以参与其他进行中的拼团，或自己开一个新团。</p>';
        } else {
            $subject = '[' . $site . '] 拼团未成团，付款已退回';
            $body = '<p style="margin:0 0 12px">很遗憾，您参与的 <strong>' . $size . ' 人团</strong> 未能在规定时间内成团。</p>'
                . self::mailTable($rows)
                . '<p style="margin:16px 0 0">已付款项已退回您的账户余额（可随时提现），可前往个人中心查看。</p>';
        }
        return Mirai_sendMail($mail, $subject, self::mailLayout($site, $body));
    }

    private static function notifyAdminGroupSuccess($members)
    {
        if (!function_exists('Mirai_sendMail') || empty($members)) {
            return;
        }
        $leader = null;
        foreach ($members as $order) {
            if ((self::orderGbMeta($order)['role'] ?? '') === 'leader') {
                $leader = $order;
                break;
            }
        }
        $leader = $leader ?? $members[0];
        if (!empty(self::orderGbMeta($leader)['admin_notified'])) {
            return;
        }

        try {
            $db = Typecho_Db::get();
            $admins = $db->fetchAll($db->select('mail')->from('table.users')
                ->where('`group` = ?', 'administrator')->where('LENGTH(mail) > 0')->limit(3));
        } catch (Throwable $e) {
            $admins = [];
        }
        if (empty($admins)) {
            return;
        }

        $gb = self::orderGbMeta($leader);
        $site = function_exists('Mirai_getSiteTitle') ? Mirai_getSiteTitle() : '站点';
        $size = (int)($gb['size'] ?? 0);
        $lines = '';
        foreach ($members as $order) {
            $m = self::orderGbMeta($order);
            $lines .= '<tr><td style="padding:8px 10px;border-bottom:1px solid #eee">' . htmlspecialchars((string)($m['qq'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td style="padding:8px 10px;border-bottom:1px solid #eee">' . htmlspecialchars((string)($m['domain'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td style="padding:8px 10px;border-bottom:1px solid #eee">' . ((($m['role'] ?? '') === 'leader') ? '团长' : '成员') . '</td></tr>';
        }
        $body = '<p style="margin:0 0 12px">有一个 <strong>' . $size . ' 人团</strong> 已成团，共 <strong>' . count($members) . '</strong> 个名额需要开通主题许可。</p>'
            . '<table style="border-collapse:collapse;width:100%;font-size:14px"><thead><tr>'
            . '<th style="padding:8px 10px;text-align:left;border-bottom:1px solid #ddd">QQ 号码</th>'
            . '<th style="padding:8px 10px;text-align:left;border-bottom:1px solid #ddd">站点域名</th>'
            . '<th style="padding:8px 10px;text-align:left;border-bottom:1px solid #ddd">身份</th></tr></thead>'
            . '<tbody>' . $lines . '</tbody></table>'
            . '<p style="margin:16px 0 0;color:#666;font-size:13px">团号：' . htmlspecialchars((string)($gb['group_id'] ?? ''), ENT_QUOTES, 'UTF-8')
            . ' · 成团时间：' . date('Y-m-d H:i') . '<br>请留意官方 QQ 群消息，核对以上用户的团号与域名后开通主题许可。</p>';

        foreach ($admins as $admin) {
            Mirai_sendMail((string)$admin['mail'], '[' . $site . '] 新拼团成团：' . $size . ' 人团 · ' . count($members) . ' 人待开通', self::mailLayout($site, $body));
        }
        self::setGbMeta($leader['order_no'], ['admin_notified' => 1]);
    }

    private static function mailLayout($site, $body)
    {
        return '<div style="max-width:560px;margin:0 auto;padding:24px;background:#fff;border:1px solid #eee;border-radius:12px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;color:#222;font-size:14px;line-height:1.7">'
            . '<h2 style="margin:0 0 16px;font-size:18px;color:#007fff">' . htmlspecialchars((string)$site, ENT_QUOTES, 'UTF-8') . ' · 拼团通知</h2>'
            . $body
            . '<p style="margin:24px 0 0;color:#999;font-size:12px;border-top:1px solid #eee;padding-top:12px">此邮件由系统自动发送，请勿直接回复。</p></div>';
    }

    private static function mailTable(array $rows)
    {
        $html = '<table style="border-collapse:collapse;width:100%;font-size:14px">';
        foreach ($rows as $k => $v) {
            $html .= '<tr><td style="padding:8px 10px;border:1px solid #eee;background:#fafafa;color:#666;width:90px">' . htmlspecialchars((string)$k, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td style="padding:8px 10px;border:1px solid #eee">' . htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }
        return $html . '</table>';
    }

    public static function normalizeDomain($domain)
    {
        $domain = trim((string)$domain);
        $domain = preg_replace('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', '', $domain);
        $domain = rtrim($domain, '/');
        $domain = preg_replace('~[/:?#\s].*$~', '', $domain);
        $domain = strtolower($domain);
        if (strlen($domain) > 253) {
            return '';
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $domain)) {
            return '';
        }
        return $domain;
    }

    public static function normalizeQq($qq)
    {
        $qq = preg_replace('/\D+/', '', (string)$qq);
        return preg_match('/^[1-9]\d{4,10}$/', $qq) ? $qq : '';
    }

    public static function normalizeGroupId($groupId)
    {
        return preg_replace('/[^A-Za-z0-9]/', '', (string)$groupId);
    }

    public static function maskQq($qq)
    {
        $qq = (string)$qq;
        $len = strlen($qq);
        if ($len <= 5) {
            return $qq;
        }
        return substr($qq, 0, 3) . str_repeat('*', max(1, $len - 5)) . substr($qq, -2);
    }

    public static function maskDomain($domain)
    {
        $domain = (string)$domain;
        $parts = explode('.', $domain);
        if (count($parts) < 2) {
            return $domain;
        }
        $label = $parts[0];
        if (strlen($label) <= 2) {
            $parts[0] = $label . '***';
        } else {
            $parts[0] = substr($label, 0, 1) . str_repeat('*', max(1, strlen($label) - 2)) . substr($label, -1);
        }
        return implode('.', $parts);
    }

    public static function getGroupPayload($groupId, $uid = 0)
    {
        $groupId = self::normalizeGroupId($groupId);
        if ($groupId === '') {
            return null;
        }

        $leader = self::getLeader($groupId);
        if (!$leader) {
            return null;
        }
        $leaderGb = self::orderGbMeta($leader);
        $size = (int)($leaderGb['size'] ?? 0);
        $members = self::getGroupPaidMembers($groupId);
        $pending = self::getGroupPendingMembers($groupId);
        $count = count($members);
        $reserved = $count + count($pending);
        $left = max(0, $size - $reserved);
        $success = self::gbStatus($leader) === 'success' || ($size > 0 && $count >= $size);
        $expired = !$success && self::isGroupExpired($leader);

        $startAt = self::groupStartAt($leader);
        $expireAt = $startAt > 0 ? $startAt + self::groupExpireSeconds($leader, $leaderGb) : 0;

        $memberList = [];
        $myRole = '';
        foreach ($members as $member) {
            $mgb = self::orderGbMeta($member);
            if ($uid > 0 && (int)$member['uid'] === (int)$uid) {
                $myRole = (string)($mgb['role'] ?? 'member');
            }
            $memberList[] = [
                'uid'     => (int)$member['uid'],
                'role'    => $mgb['role'] ?? '',
                'name'    => self::userDisplayName((int)$member['uid']),
                'avatar'  => self::userAvatar((int)$member['uid']),
                'qq'      => self::maskQq($mgb['qq'] ?? ''),
                'domain'  => self::maskDomain($mgb['domain'] ?? ''),
                'paid_at' => (int)$member['paid_at'],
            ];
        }

        $leaderName = self::userDisplayName((int)$leader['uid']);

        return [
            'group_id'     => $groupId,
            'size'         => $size,
            'price'        => number_format((float)($leaderGb['price'] ?? 0), 2, '.', ''),
            'count'        => $count,
            'reserved'     => $reserved,
            'pending'      => count($pending),
            'left'         => $left,
            'success'      => $success,
            'expired'      => $expired,
            'start_at'     => $startAt,
            'expire_at'    => $expireAt,
            'leader'       => $leaderName,
            'leader_avatar' => self::userAvatar((int)$leader['uid']),
            'members'      => $memberList,
            'my_role'      => $myRole,
            'can_join'     => $leader['status'] === 'paid' && !$success && !$expired && $left > 0 && $myRole === '',
        ];
    }

    public static function userAvatar($uid)
    {
        if ($uid <= 0) {
            return function_exists('Mirai_getDefaultAvatar') ? Mirai_getDefaultAvatar() : '';
        }
        return function_exists('Mirai_getUserAvatar') ? (string)Mirai_getUserAvatar($uid) : '';
    }

    public static function getOpenGroups()
    {
        $orders = self::getGroupbuyOrders(true);

        $leaders = [];
        $counts = [];
        $memberUids = [];
        foreach ($orders as $order) {
            $gb = self::orderGbMeta($order);
            $gid = $gb['group_id'] ?? '';
            if ($gid === '') {
                continue;
            }
            $gbStatus = self::gbStatus($order);
            if ($order['status'] === 'paid' && ($gbStatus === 'joined' || $gbStatus === 'success')) {
                $counts[$gid]['paid'] = ($counts[$gid]['paid'] ?? 0) + 1;
                $memberUids[$gid][] = (int)$order['uid'];
            } elseif ($order['status'] === 'pending' && !Mirai_payIsOrderExpired($order) && $gbStatus === 'joined') {
                $counts[$gid]['pending'] = ($counts[$gid]['pending'] ?? 0) + 1;
            }
            if (($gb['role'] ?? '') === 'leader' && !isset($leaders[$gid])) {
                $leaders[$gid] = [$order, $gb];
            }
        }

        $list = [];
        foreach ($leaders as $gid => $leaderInfo) {
            list($leader, $lgb) = $leaderInfo;
            if ($leader['status'] !== 'paid' || self::gbStatus($leader) !== 'joined' || self::isGroupExpired($leader)) {
                continue;
            }
            $size = (int)($lgb['size'] ?? 0);
            $paid = (int)($counts[$gid]['paid'] ?? 0);
            $pending = (int)($counts[$gid]['pending'] ?? 0);
            $reserved = $paid + $pending;
            if ($size < 2 || $paid >= $size || $reserved >= $size) {
                continue;
            }

            $start = self::groupStartAt($leader);
            $avatars = [];
            foreach (array_slice($memberUids[$gid] ?? [], 0, $size) as $muid) {
                $avatars[] = self::userAvatar($muid);
            }
            $list[] = [
                'group_id'      => $gid,
                'size'          => $size,
                'price'         => number_format((float)($lgb['price'] ?? 0), 2, '.', ''),
                'count'         => $paid,
                'left'          => max(0, $size - $reserved),
                'pending'       => $pending,
                'leader'        => self::userDisplayName((int)$leader['uid']),
                'leader_avatar' => self::userAvatar((int)$leader['uid']),
                'avatars'       => $avatars,
                'created'       => $start,
                'expire_at'     => $start > 0 ? $start + self::groupExpireSeconds($leader, $lgb) : 0,
            ];
        }

        usort($list, function ($a, $b) {
            if ($a['left'] !== $b['left']) {
                return $a['left'] - $b['left'];
            }
            if ($a['expire_at'] !== $b['expire_at']) {
                return $a['expire_at'] - $b['expire_at'];
            }
            return strcmp($a['group_id'], $b['group_id']);
        });

        return $list;
    }

    private static function userDisplayName($uid)
    {
        static $names = [];
        if ($uid <= 0) {
            return '';
        }
        if (!array_key_exists($uid, $names)) {
            $name = '';
            try {
                $db = Typecho_Db::get();
                $row = $db->fetchRow(
                    $db->select('name', 'screenName')->from('table.users')->where('uid = ?', $uid)->limit(1)
                );
                if ($row) {
                    $name = trim((string)(($row['screenName'] ?? '') ?: ($row['name'] ?? '')));
                }
            } catch (Throwable $e) {
            }
            $names[$uid] = $name !== '' ? $name : 'UID ' . $uid;
        }
        return $names[$uid];
    }

    public static function userOrdersPayload($uid)
    {
        $uid = (int)$uid;
        if ($uid <= 0) {
            return [];
        }
        self::loadThemeFunctions();

        $list = [];
        foreach (self::getGroupbuyOrders() as $order) {
            if ((int)$order['uid'] !== $uid) {
                continue;
            }
            $gb = self::orderGbMeta($order);
            $status = $order['status'];
            if ($status === 'pending' && Mirai_payIsOrderExpired($order)) {
                $status = 'closed';
            }
            $list[] = [
                'order_no'  => $order['order_no'],
                'group_id'  => $gb['group_id'] ?? '',
                'role'      => $gb['role'] ?? '',
                'size'      => (int)($gb['size'] ?? 0),
                'qq'        => $gb['qq'] ?? '',
                'domain'    => $gb['domain'] ?? '',
                'amount'    => number_format((float)$order['amount'], 2, '.', ''),
                'status'    => $status,
                'gb_status' => self::gbStatus($order),
                'created'   => (int)$order['created'],
                'paid_at'   => (int)$order['paid_at'],
            ];
        }

        usort($list, function ($a, $b) {
            $ta = $a['paid_at'] > 0 ? $a['paid_at'] : $a['created'];
            $tb = $b['paid_at'] > 0 ? $b['paid_at'] : $b['created'];
            return $tb - $ta;
        });
        return $list;
    }

    public static function pageContext()
    {
        self::loadThemeFunctions();
        self::reconcileThrottled();

        $options = Typecho_Widget::widget('Widget_Options');
        $request = Typecho_Request::getInstance();
        $cfg = self::getConfig();
        $user = Mirai_user();
        $loggedIn = $user->hasLogin();
        $uid = $loggedIn ? (int)$user->uid : 0;

        $index = (string)$options->index;
        $siteUrl = rtrim((string)$options->siteUrl, '/');
        $pageUrl = Typecho_Common::url('/groupbuy', $index);
        $apiUrl = Typecho_Common::url('/groupbuy/api', $index);
        $assetsUrl = self::assetsUrl();

        $loginModal = function_exists('Mirai_isUserCenterAuthEnabled') && Mirai_isUserCenterAuthEnabled($options);
        $loginUrl = Typecho_Common::url('/user', $index);
        if (function_exists('Mirai_getPageUrlBySlug')) {
            $loginUrl = Mirai_getPageUrlBySlug('user') ?: $loginUrl;
        }

        $methodKeys = Mirai_payMethods();
        $methods = [];
        foreach ($methodKeys as $method) {
            $methods[] = [
                'key'   => $method,
                'label' => Mirai_payMethodLabel($method),
                'icon'  => self::methodIcon($method),
            ];
        }

        $balance = null;
        if ($loggedIn && in_array('balance', $methodKeys, true)) {
            $wallet = Mirai_payGetWallet($uid, true);
            $balance = number_format((float)($wallet['balance'] ?? 0), 2, '.', '');
        }

        $prefillGroup = self::normalizeGroupId((string)$request->get('group', ''));
        $group = $prefillGroup !== '' ? self::getGroupPayload($prefillGroup, $uid) : null;
        $token = \Widget\Security::alloc()->getToken('mirai_groupbuy');

        $userName = '';
        if ($loggedIn) {
            $userName = trim((string)(($user->screenName ?: $user->name) ?? ''));
        }

        $jsState = [
            'api'          => $apiUrl,
            'token'        => $token,
            'logged'       => $loggedIn,
            'enabled'      => $cfg['enabled'] === '1',
            'siteUrl'      => $siteUrl,
            'pageUrl'      => $pageUrl,
            'themeUrl'     => rtrim((string)(function_exists('Mirai_getThemeUrl') ? Mirai_getThemeUrl() : ''), '/') . '/',
            'loginUrl'     => $loginUrl,
            'loginModal'   => $loginModal,
            'prefillGroup' => $prefillGroup,
            'tiers'        => $cfg['tiers'],
            'methods'      => array_column($methods, 'key'),
            'product'      => $cfg['product_name'],
            'balance'      => $balance,
            'officialUrl'  => self::OFFICIAL_URL,
            'qqGroup'      => self::QQ_GROUP,
            'qqGroupUrl'   => self::QQ_GROUP_URL,
        ];

        return [
            'enabled'      => $cfg['enabled'] === '1',
            'cfg'          => $cfg,
            'siteUrl'      => $siteUrl,
            'pageUrl'      => $pageUrl,
            'apiUrl'       => $apiUrl,
            'assetsUrl'    => $assetsUrl,
            'themeUrl'     => function_exists('Mirai_getThemeUrl') ? Mirai_getThemeUrl() : '',
            'loginUrl'     => $loginUrl,
            'loginModal'   => $loginModal,
            'loggedIn'     => $loggedIn,
            'userName'     => $userName,
            'balance'      => $balance,
            'methods'      => $methods,
            'defaultMethod'=> in_array('balance', $methodKeys, true) ? 'balance' : ($methodKeys[0] ?? 'balance'),
            'openGroups'   => self::getOpenGroups(),
            'prefillGroup' => $prefillGroup,
            'group'        => $group,
            'myOrders'     => $loggedIn ? self::userOrdersPayload($uid) : [],
            'jsState'      => json_encode($jsState, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ];
    }

    public static function methodIcon($method)
    {
        static $map = [
            'balance' => 'balance.svg',
            'wechat'  => 'wechat-pay.svg',
            'alipay'  => 'alipay.svg',
            'qq'      => 'QQ-Pay.svg',
        ];
        if (!isset($map[$method])) {
            return '';
        }
        $themeUrl = function_exists('Mirai_getThemeUrl') ? Mirai_getThemeUrl() : '';
        return $themeUrl !== '' ? $themeUrl . '/assets/images/' . $map[$method] : '';
    }

    public static function getAdminOrders($filter = 'all')
    {
        self::loadThemeFunctions();
        self::reconcile();

        $filter = (string)$filter;
        $allowed = ['all', 'success', 'fulfill', 'pending', 'refunded'];
        if (!in_array($filter, $allowed, true)) {
            $filter = 'all';
        }

        $orders = self::getGroupbuyOrders(true);
        $paidCounts = [];
        foreach ($orders as $order) {
            if ($order['status'] !== 'paid') {
                continue;
            }
            $gb = self::orderGbMeta($order);
            if (in_array(self::gbStatus($order), ['joined', 'success'], true)) {
                $gid = $gb['group_id'] ?? '';
                if ($gid !== '') {
                    $paidCounts[$gid] = ($paidCounts[$gid] ?? 0) + 1;
                }
            }
        }

        $users = [];
        $uids = [];
        foreach ($orders as $order) {
            $uids[(int)$order['uid']] = true;
        }
        if (!empty($uids)) {
            try {
                $db = Typecho_Db::get();
                $rows = $db->fetchAll(
                    $db->select('uid', 'name', 'screenName', 'mail')->from('table.users')
                        ->where('uid IN ?', array_keys($uids))
                );
                foreach ($rows as $row) {
                    $users[(int)$row['uid']] = $row;
                }
            } catch (Throwable $e) {
            }
        }

        $leaders = [];
        foreach ($orders as $order) {
            $gb = self::orderGbMeta($order);
            if (($gb['role'] ?? '') === 'leader' && !empty($gb['group_id'])) {
                $leaders[$gb['group_id']] = $order;
            }
        }

        $out = [];
        foreach ($orders as $order) {
            $gb = self::orderGbMeta($order);
            $gbStatus = self::gbStatus($order);
            $gid = $gb['group_id'] ?? '';
            $uid = (int)$order['uid'];
            $user = $users[$uid] ?? [];
            $leader = $gid !== '' ? ($leaders[$gid] ?? null) : null;
            $orderStatus = $order['status'];
            if ($orderStatus === 'pending' && Mirai_payIsOrderExpired($order)) {
                $orderStatus = 'closed';
            }

            $row = [
                'order_no'      => $order['order_no'],
                'uid'           => $uid,
                'user_name'     => trim((string)(($user['screenName'] ?? '') ?: ($user['name'] ?? ''))),
                'user_avatar'   => self::userAvatar($uid),
                'user_mail'     => (string)($user['mail'] ?? ''),
                'group_id'      => $gid,
                'role'          => $gb['role'] ?? '',
                'size'          => (int)($gb['size'] ?? 0),
                'qq'            => $gb['qq'] ?? '',
                'domain'        => $gb['domain'] ?? '',
                'amount'        => (float)$order['amount'],
                'status'        => $orderStatus,
                'gb_status'     => $gbStatus,
                'refund_reason' => $gb['refund_reason'] ?? '',
                'fulfilled'     => !empty($gb['fulfilled']),
                'deletable'     => $order['status'] !== 'paid',
                'created'       => (int)$order['created'],
                'paid_at'       => (int)$order['paid_at'],
                'group_paid'    => (int)($paidCounts[$gid] ?? 0),
                'group_expired' => $leader ? self::isGroupExpired($leader) : false,
            ];

            if ($filter === 'success' && $gbStatus !== 'success') {
                continue;
            }
            if ($filter === 'fulfill' && ($gbStatus !== 'success' || $row['fulfilled'])) {
                continue;
            }
            if ($filter === 'pending' && $orderStatus !== 'pending') {
                continue;
            }
            if ($filter === 'refunded' && $gbStatus !== 'refunded') {
                continue;
            }

            $out[] = $row;
        }

        usort($out, function ($a, $b) {
            $ta = $a['paid_at'] > 0 ? $a['paid_at'] : $a['created'];
            $tb = $b['paid_at'] > 0 ? $b['paid_at'] : $b['created'];
            return $tb - $ta;
        });

        return $out;
    }

    public static function getAdminStats()
    {
        self::loadThemeFunctions();
        $orders = self::getGroupbuyOrders(true);
        $groups = [];
        $successGroups = [];
        $refundedGroups = [];
        $stats = [
            'groups'          => 0,
            'success_groups'  => 0,
            'refunded_groups' => 0,
            'pending_orders'  => 0,
            'success_orders'  => 0,
            'fulfilled'       => 0,
            'refunded_orders' => 0,
            'amount'          => 0.0,
        ];

        foreach ($orders as $order) {
            $gb = self::orderGbMeta($order);
            $gid = $gb['group_id'] ?? '';
            $status = self::gbStatus($order);
            if ($gid !== '') {
                $groups[$gid] = true;
            }
            if ($status === 'success') {
                $stats['success_orders']++;
                if (!empty($gb['fulfilled'])) {
                    $stats['fulfilled']++;
                }
                if ($gid !== '') {
                    $successGroups[$gid] = true;
                }
                $stats['amount'] += (float)$order['amount'];
            } elseif ($status === 'refunded') {
                $stats['refunded_orders']++;
                if ($gid !== '') {
                    $refundedGroups[$gid] = true;
                }
            }
            if ($order['status'] === 'pending' && !Mirai_payIsOrderExpired($order)) {
                $stats['pending_orders']++;
            }
        }

        $stats['groups'] = count($groups);
        $stats['success_groups'] = count($successGroups);
        $stats['refunded_groups'] = count($refundedGroups);
        return $stats;
    }

    public static function markFulfilled($orderNo)
    {
        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== self::ORDER_TYPE) {
            return false;
        }
        if (self::gbStatus($order) !== 'success') {
            return false;
        }
        return self::setGbMeta($orderNo, ['fulfilled' => 1, 'fulfilled_at' => time()]);
    }

    public static function deleteOrder($orderNo)
    {
        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== self::ORDER_TYPE) {
            return [false, '订单不存在'];
        }
        if ($order['status'] === 'paid') {
            return [false, '已付款的拼团订单不能删除，请先处理退款'];
        }
        try {
            $db = Typecho_Db::get();
            $db->query($db->delete(Mirai_payTable('orders'))->where('order_no = ?', $orderNo));
            self::invalidateOrders();
            return [true, '订单已删除'];
        } catch (Throwable $e) {
            return [false, '删除失败：' . $e->getMessage()];
        }
    }
}
