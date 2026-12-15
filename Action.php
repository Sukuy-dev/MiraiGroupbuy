<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

require_once __DIR__ . '/Core.php';

class MiraiGroupbuy_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function action()
    {
        $user = Typecho_Widget::widget('Widget_User');
        $user->pass('administrator');
        Typecho_Widget::widget('Widget_Security')->protect();

        $request = Typecho_Request::getInstance();
        $notice = Typecho_Widget::widget('Widget_Notice');
        $db = Typecho_Db::get();
        $options = Typecho_Widget::widget('Widget_Options');

        if ($request->isPost()) {
            $do = (string)$request->get('do', '');
            if ($do === 'fulfill') {
                $this->fulfill($notice);
            } elseif ($do === 'delete') {
                $this->delete($notice);
            } else {
                $this->saveConfig($request, $notice);
            }
        }

        $this->redirectBack($options);
    }

    private function saveConfig($request, $notice)
    {
        $enabled = (string)$request->get('enabled', '') === '1' ? '1' : '0';
        $notifyEmail = (string)$request->get('notify_email', '') === '1' ? '1' : '0';

        $sizes = $request->get('size', []);
        $prices = $request->get('price', []);
        if (!is_array($sizes) || !is_array($prices)) {
            $notice->set(_t('团型数据格式错误'), 'error');
            return;
        }

        $tiers = [];
        foreach ($sizes as $i => $size) {
            $price = isset($prices[$i]) ? round((float)$prices[$i], 2) : 0;
            $tiers[] = ['size' => (int)$size, 'price' => $price];
        }

        $saved = MiraiGroupbuy_Core::saveConfig([
            'enabled'      => $enabled,
            'title'        => (string)$request->get('title', ''),
            'subtitle'     => (string)$request->get('subtitle', ''),
            'product_name' => (string)$request->get('product_name', ''),
            'expire_hours' => (int)$request->get('expire_hours', 24),
            'notify_email' => $notifyEmail,
            'tiers'        => $tiers,
        ]);

        if ($saved) {
            $notice->set(_t('拼团配置已保存'), 'success');
        } else {
            $notice->set(_t('拼团配置保存失败，请检查数据库写入权限'), 'error');
        }
    }

    private function fulfill($notice)
    {
        $orderNo = (string)Typecho_Request::getInstance()->get('order_no', '');
        if (!MiraiGroupbuy_Core::loadThemeFunctions() || !function_exists('Mirai_payValidOrderNo')) {
            $notice->set(_t('支付组件加载失败，请检查 Mirai 主题支付文件'), 'error');
            return;
        }
        if (!Mirai_payValidOrderNo($orderNo)) {
            $notice->set(_t('订单号格式错误'), 'error');
            return;
        }
        if (MiraiGroupbuy_Core::markFulfilled($orderNo)) {
            $notice->set(_t('已标记为已开通：%s', $orderNo), 'success');
        } else {
            $notice->set(_t('标记失败：订单不存在或尚未成团'), 'error');
        }
    }

    private function delete($notice)
    {
        $orderNo = (string)Typecho_Request::getInstance()->get('order_no', '');
        if (!MiraiGroupbuy_Core::loadThemeFunctions() || !function_exists('Mirai_payValidOrderNo')) {
            $notice->set(_t('支付组件加载失败，请检查 Mirai 主题支付文件'), 'error');
            return;
        }
        if (!Mirai_payValidOrderNo($orderNo)) {
            $notice->set(_t('订单号格式错误'), 'error');
            return;
        }
        list($ok, $msg) = MiraiGroupbuy_Core::deleteOrder($orderNo);
        $notice->set($ok ? _t('订单 %s 已删除', $orderNo) : _t($msg), $ok ? 'success' : 'error');
    }

    private function redirectBack($options)
    {
        $referer = (string)Typecho_Request::getInstance()->getReferer();
        $host = isset($_SERVER['HTTP_HOST']) ? strtolower((string)$_SERVER['HTTP_HOST']) : '';
        $panelUrl = Typecho_Common::url('/admin/extending.php?panel=' . urlencode(MiraiGroupbuy_Plugin::PANEL_ORDERS), $options->siteUrl);

        $target = $panelUrl;
        if ($referer !== '') {
            $parts = @parse_url($referer);
            if (!empty($parts['host']) && $parts['host'] !== '' && strtolower($parts['host']) === $host && (!isset($parts['scheme']) || in_array(strtolower($parts['scheme']), ['http', 'https'], true))) {
                $target = $referer;
            }
        }

        $this->response->redirect($target);
    }
}
