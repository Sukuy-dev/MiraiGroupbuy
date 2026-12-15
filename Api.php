<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

require_once __DIR__ . '/Core.php';

class MiraiGroupbuy_Api extends Typecho_Widget
{

    const CREATE_RATE_LIMIT = 10;

    public function render()
    {

        $this->obLevel = 0;
        ob_start();
        @ini_set('display_errors', '0');

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex, nofollow');
        }

        try {
            if (!MiraiGroupbuy_Core::loadThemeFunctions()) {
                throw new RuntimeException('Mirai 主题支付模块未加载');
            }

            $action = (string)$this->request->get('action', '');
            if ($action === 'create' || $action === 'status') {
                MiraiGroupbuy_Core::reconcile();
            }

            $user = Mirai_user();
            $uid = $user->hasLogin() ? (int)$user->uid : 0;

            switch ($action) {
                case 'create':
                    $this->json($this->create($uid));
                    break;
                case 'resume':
                    $this->json($this->resume($uid));
                    break;
                case 'status':
                    $this->json($this->status($uid));
                    break;
                case 'group':
                    $this->json($this->group($uid));
                    break;
                case 'my':
                    $this->json($this->my($uid));
                    break;
                case 'open':
                    $this->json(['success' => true, 'list' => MiraiGroupbuy_Core::getOpenGroups()]);
                    break;
                default:
                    $this->json(['success' => false, 'msg' => '无效请求']);
            }
        } catch (Throwable $e) {
            error_log('[MiraiGroupbuy] API error: ' . $e->getMessage());
            $this->json(['success' => false, 'msg' => '系统错误，请稍后重试']);
        }
    }

    private $obLevel = 0;

    private function json($payload)
    {

        while (ob_get_level() > $this->obLevel) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function tooFast()
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        $key = 'mirai_groupbuy_create_limit';
        $now = time();
        if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
            $_SESSION[$key] = [];
        }
        $_SESSION[$key] = array_values(array_filter($_SESSION[$key], function ($ts) use ($now) {
            return (int)$ts > $now - 60;
        }));
        if (count($_SESSION[$key]) >= self::CREATE_RATE_LIMIT) {
            return true;
        }
        $_SESSION[$key][] = $now;
        return false;
    }

    private function create($uid)
    {
        if (!$this->request->isPost()) {
            return ['success' => false, 'msg' => '非法请求'];
        }

        $token = (string)$this->request->get('token', '');
        $expected = \Widget\Security::alloc()->getToken('mirai_groupbuy');
        if ($token === '' || $expected === '' || !hash_equals($expected, $token)) {
            return ['success' => false, 'msg' => '页面已过期，请刷新后重试'];
        }
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '请先登录', 'need_login' => true];
        }
        if ($this->tooFast()) {
            return ['success' => false, 'msg' => '操作过于频繁，请稍后再试'];
        }

        $created = MiraiGroupbuy_Core::createOrder(
            $uid,
            (int)$this->request->get('size', 0),
            (string)$this->request->get('qq', ''),
            (string)$this->request->get('domain', ''),
            (string)$this->request->get('group_id', ''),
            (string)$this->request->get('payment_method', 'balance')
        );
        if (empty($created['success'])) {
            return $created;
        }

        $payment = MiraiGroupbuy_Core::processPayment($created['order_no'], (string)$this->request->get('payment_method', 'balance'));
        if (!is_array($payment)) {
            return ['success' => false, 'msg' => '支付发起失败', 'order_no' => $created['order_no']];
        }

        $payment['order_no'] = $payment['order_no'] ?? $created['order_no'];
        $payment['group_id'] = $payment['group_id'] ?? $created['group_id'];
        $payment['role'] = $created['role'];
        if (empty($payment['success']) && empty($payment['paid'])) {
            $payment['group_id'] = $created['group_id'];
        }
        return $payment;
    }

    private function resume($uid)
    {
        if (!$this->request->isPost()) {
            return ['success' => false, 'msg' => '非法请求'];
        }
        $token = (string)$this->request->get('token', '');
        $expected = \Widget\Security::alloc()->getToken('mirai_groupbuy');
        if ($token === '' || $expected === '' || !hash_equals($expected, $token)) {
            return ['success' => false, 'msg' => '页面已过期，请刷新后重试'];
        }
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '请先登录', 'need_login' => true];
        }
        return MiraiGroupbuy_Core::resumeOrder(
            $uid,
            (string)$this->request->get('order_no', ''),
            (string)$this->request->get('payment_method', 'balance')
        );
    }

    private function status($uid)
    {
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '请先登录', 'need_login' => true];
        }

        $orderNo = (string)$this->request->get('order_no', '');
        if (!Mirai_payValidOrderNo($orderNo)) {
            return ['success' => false, 'msg' => '订单号格式错误'];
        }

        $order = Mirai_payGetOrder($orderNo);
        if (!$order || $order['order_type'] !== MiraiGroupbuy_Core::ORDER_TYPE) {
            return ['success' => false, 'msg' => '订单不存在'];
        }
        if ((int)$order['uid'] !== $uid) {
            return ['success' => false, 'msg' => '无权查看'];
        }

        if ($order['status'] === 'pending') {
            if (MiraiGroupbuy_Core::keepOrderPayable($order)) {
                $order = Mirai_payGetOrder($orderNo);
            }
            $order = Mirai_api_payTrySyncOrderPaid($order);
            if (is_array($order) && $order['status'] === 'paid') {
                MiraiGroupbuy_Core::onOrderPaid($orderNo);
            }
        } elseif ($order['status'] === 'paid') {
            MiraiGroupbuy_Core::onOrderPaid($orderNo);
        }

        $order = Mirai_payGetOrder($orderNo);
        if (!$order) {
            return ['success' => false, 'msg' => '订单不存在'];
        }
        $gb = MiraiGroupbuy_Core::orderGbMeta($order);
        $groupId = $gb['group_id'] ?? '';
        $gbStatus = $gb['status'] ?? '';

        return [
            'success'   => true,
            'paid'      => $order['status'] === 'paid',
            'status'    => $order['status'],
            'gb_status' => $gbStatus,
            'group_id'  => $groupId,
            'group'     => $groupId !== '' ? MiraiGroupbuy_Core::getGroupPayload($groupId, $uid) : null,
        ];
    }

    private function group($uid)
    {
        $groupId = MiraiGroupbuy_Core::normalizeGroupId((string)$this->request->get('group_id', ''));
        if ($groupId === '') {
            return ['success' => false, 'msg' => '缺少团号'];
        }
        MiraiGroupbuy_Core::reconcileGroup($groupId);
        $group = MiraiGroupbuy_Core::getGroupPayload($groupId, $uid);
        if (!$group) {
            return ['success' => false, 'msg' => '拼团不存在'];
        }
        return ['success' => true, 'group' => $group];
    }

    private function my($uid)
    {
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '请先登录', 'need_login' => true];
        }
        return ['success' => true, 'list' => MiraiGroupbuy_Core::userOrdersPayload($uid)];
    }
}
