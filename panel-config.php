<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

$adminDir = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/common.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/header.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/menu.php';

if (!Typecho_Widget::widget('Widget_User')->pass('administrator')) {
    throw new Typecho_Widget_Exception(_t('禁止访问'), 403);
}

require_once __DIR__ . '/Core.php';
MiraiGroupbuy_Core::loadThemeFunctions();

$options = Typecho_Widget::widget('Widget_Options');
$security = Typecho_Widget::widget('Widget_Security');
$cfg = MiraiGroupbuy_Core::getConfig();
$actionUrl = $security->getTokenUrl(Typecho_Common::url('/action/mirai-groupbuy', $options->index));
$assetsUrl = rtrim(Typecho_Common::url('/usr/plugins/MiraiGroupbuy/assets', $options->index), '/');
?>
<main class="main">
    <div class="body container">
        <div class="typecho-page-title">
            <h2>拼团活动配置</h2>
        </div>
        <div class="row typecho-page-main" role="main">
            <div class="col-mb-12 col-tb-8 col-tb-offset-2">
                <form method="post" action="<?php echo $actionUrl; ?>" class="typecho-form">
                    <input type="hidden" name="do" value="save_config">

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label" for="gb-enabled">启用拼团活动</label>
                            <label><input type="checkbox" name="enabled" id="gb-enabled" value="1" <?php echo $cfg['enabled'] === '1' ? 'checked' : ''; ?>> 开启前台拼团页面与下单</label>
                        </li>
                    </ul>

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label" for="gb-title">活动标题</label>
                            <input type="text" id="gb-title" name="title" class="text w-100" value="<?php echo htmlspecialchars($cfg['title'], ENT_QUOTES, 'UTF-8'); ?>">
                        </li>
                    </ul>

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label" for="gb-subtitle">副标题</label>
                            <input type="text" id="gb-subtitle" name="subtitle" class="text w-100" value="<?php echo htmlspecialchars($cfg['subtitle'], ENT_QUOTES, 'UTF-8'); ?>">
                        </li>
                    </ul>

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label" for="gb-product">商品名称</label>
                            <input type="text" id="gb-product" name="product_name" class="text w-100" value="<?php echo htmlspecialchars($cfg['product_name'], ENT_QUOTES, 'UTF-8'); ?>">
                        </li>
                    </ul>

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label" for="gb-expire">团有效期（小时）</label>
                            <input type="number" id="gb-expire" name="expire_hours" class="text" min="1" value="<?php echo (int)$cfg['expire_hours']; ?>">
                            <p class="description">开团支付后超过该时长未成团，将自动退款至成员余额。</p>
                        </li>
                    </ul>

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label">人数与价格</label>
                            <div id="gb-tiers">
                                <?php foreach ($cfg['tiers'] as $t): ?>
                                <div class="gb-tier-row">
                                    <input type="number" name="size[]" class="text" min="2" placeholder="人数" value="<?php echo (int)$t['size']; ?>" style="width:120px;">
                                    <input type="text" name="price[]" class="text" placeholder="价格" value="<?php echo htmlspecialchars($t['price'], ENT_QUOTES, 'UTF-8'); ?>" style="width:160px;">
                                    <button type="button" class="btn btn-xs btn-warn gb-tier-del">删除</button>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <button type="button" class="btn btn-xs" id="gb-tier-add">+ 添加一档</button>
                            <p class="description">例如：2 人团 79.90、3 人团 58.80。价格以服务端为准；修改价格不影响已成团成员的订单价格。</p>
                        </li>
                    </ul>

                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label" for="gb-email">邮件通知</label>
                            <label><input type="checkbox" name="notify_email" id="gb-email" value="1" <?php echo $cfg['notify_email'] === '1' ? 'checked' : ''; ?>> 成团 / 未成团时发送邮件通知（使用主题 SMTP）</label>
                        </li>
                    </ul>

                    <ul class="typecho-option typecho-option-submit">
                        <li>
                            <button type="submit" class="btn primary">保存配置</button>
                        </li>
                    </ul>
                </form>
            </div>
        </div>
    </div>
</main>

<link rel="stylesheet" href="<?php echo htmlspecialchars($assetsUrl . '/groupbuy-admin.css?v=4.1.0', ENT_QUOTES, 'UTF-8'); ?>">
<script src="<?php echo htmlspecialchars($assetsUrl . '/groupbuy-admin.js', ENT_QUOTES, 'UTF-8'); ?>" defer></script>

<?php
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/copyright.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/common-js.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/footer.php';
?>
