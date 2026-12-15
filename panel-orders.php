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
$request = Typecho_Request::getInstance();

$actionUrl = $security->getTokenUrl(Typecho_Common::url('/action/mirai-groupbuy', $options->index));
$panelUrl = $options->adminUrl('extending.php?panel=MiraiGroupbuy%2Fpanel-orders.php', true);
$configUrl = $options->adminUrl('extending.php?panel=MiraiGroupbuy%2Fpanel-config.php', true);
$adminAssetVer = '4.1.0';

$filters = ['all' => '全部', 'fulfill' => '待开通', 'success' => '已成团', 'pending' => '待支付', 'refunded' => '已退款'];
$filter = strtolower(trim((string)$request->get('status', 'all')));
if (!isset($filters[$filter])) {
    $filter = 'all';
}

$stats = MiraiGroupbuy_Core::getAdminStats();
$orders = MiraiGroupbuy_Core::getAdminOrders($filter);
$pendingFulfill = max(0, (int)$stats['success_orders'] - (int)$stats['fulfilled']);

$e = function ($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
};
$filterUrl = function ($key) use ($panelUrl, $e) {
    return $e($panelUrl . (strpos($panelUrl, '?') !== false ? '&' : '?') . 'status=' . $key);
};
$statusOf = function ($order) {
    if ($order['gb_status'] === 'success') {
        return [$order['fulfilled'] ? '已开通' : '待开通', $order['fulfilled'] ? 'is-success' : 'is-primary'];
    }
    if ($order['gb_status'] === 'refunded') {
        return ['已退款', 'is-danger'];
    }
    if ($order['status'] === 'pending') {
        return ['待支付', 'is-warning'];
    }
    if ($order['status'] === 'closed') {
        return ['已关闭', 'is-muted'];
    }
    return ['拼团中', 'is-primary'];
};
$statItems = [
    'fulfill'  => ['待开通', $pendingFulfill, 'is-fulfill'],
    'success'   => ['已成团', (int)$stats['success_groups'], 'is-success'],
    'pending'   => ['待支付', (int)$stats['pending_orders'], 'is-pending'],
    'refunded'  => ['已退款', (int)$stats['refunded_orders'], 'is-refunded'],
];
?>
<link rel="stylesheet" href="<?php echo $e(MiraiGroupbuy_Core::assetsUrl() . '/groupbuy-admin.css?v=' . $adminAssetVer); ?>">
<main class="main">
    <div class="body container">
        <div class="gb-admin-wrap">
            <header class="gb-admin-header">
                <div class="gb-admin-heading">
                    <h2>拼团订单</h2>
                    <p>查看拼团订单、开通许可与处理退款</p>
                </div>
                <a class="gb-admin-config" href="<?php echo $e($configUrl); ?>">活动配置</a>
            </header>

            <section class="gb-admin-overview" aria-label="拼团订单统计">
                <?php foreach ($statItems as $key => $item): ?>
                    <a class="gb-admin-overview-item <?php echo $item[2]; ?><?php echo $filter === $key ? ' is-active' : ''; ?>" href="<?php echo $filterUrl($key); ?>">
                        <span><?php echo $item[0]; ?></span>
                        <strong><?php echo (int)$item[1]; ?></strong>
                    </a>
                <?php endforeach; ?>
                <article class="gb-admin-overview-item is-amount">
                    <span>成团金额</span>
                    <strong><em>¥</em><?php echo number_format((float)$stats['amount'], 2); ?></strong>
                </article>
            </section>

            <section class="gb-admin-panel" aria-label="订单列表">
                <div class="gb-admin-toolbar">
                    <nav class="gb-admin-filters" aria-label="按订单状态筛选">
                        <?php foreach ($filters as $key => $label): ?>
                            <a class="gb-admin-filter<?php echo $key === $filter ? ' is-active' : ''; ?>"<?php echo $key === $filter ? ' aria-current="page"' : ''; ?> href="<?php echo $filterUrl($key); ?>"><?php echo $e($label); ?></a>
                        <?php endforeach; ?>
                    </nav>
                    <div class="gb-admin-tools">
                        <span class="gb-admin-result-count" id="gb-admin-result-count">共 <?php echo count($orders); ?> 条</span>
                        <label class="gb-admin-search">
                            <input type="search" id="gb-admin-search" placeholder="搜索订单号、团号、QQ 或域名" autocomplete="off"<?php echo empty($orders) ? ' disabled' : ''; ?>>
                        </label>
                    </div>
                </div>

                <div class="gb-admin-table-wrap">
                    <table class="gb-admin-table">
                        <thead>
                        <tr>
                            <th>成员</th>
                            <th>订单 / 团号</th>
                            <th>QQ / 邮箱</th>
                            <th>许可域名</th>
                            <th>团型 / 金额</th>
                            <th>状态</th>
                            <th>时间</th>
                            <th>操作</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($orders)): ?>
                            <tr class="gb-admin-empty-row"><td colspan="8" class="gb-admin-empty">
                                <span class="gb-admin-empty-icon" aria-hidden="true">—</span>
                                <strong>当前筛选下暂无订单</strong>
                            </td></tr>
                        <?php else: ?>
                            <?php foreach ($orders as $order):
                                list($statusText, $statusClass) = $statusOf($order);
                                $name = $order['user_name'] !== '' ? $order['user_name'] : 'UID ' . $order['uid'];
                                $size = (int)$order['size'];
                                $paid = (int)$order['group_paid'];
                                $time = (int)($order['paid_at'] > 0 ? $order['paid_at'] : $order['created']);
                                $search = implode(' ', [$name, $order['order_no'], $order['group_id'], $order['qq'], $order['user_mail'], $order['domain'], $statusText]); ?>
                                <tr data-search="<?php echo $e($search); ?>">
                                    <td data-label="成员">
                                        <div class="gb-admin-user">
                                            <img src="<?php echo $e($order['user_avatar']); ?>" alt="" width="36" height="36" loading="lazy">
                                            <div class="gb-admin-user-main">
                                                <div class="gb-admin-name"><?php echo $e($name); ?></div>
                                                <div class="gb-admin-sub"><?php echo $order['role'] === 'leader' ? '团长' : '成员'; ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="订单 / 团号">
                                        <div class="gb-admin-order-no" title="<?php echo $e($order['order_no']); ?>"><?php echo $e($order['order_no']); ?></div>
                                        <div class="gb-admin-sub gb-admin-group-no">团号 <?php echo $e($order['group_id']); ?></div>
                                    </td>
                                    <td data-label="QQ / 邮箱">
                                        <div class="gb-admin-contact"><?php echo $e($order['qq']); ?></div>
                                        <?php if ($order['user_mail'] !== ''): ?>
                                            <a class="gb-admin-mail" href="mailto:<?php echo $e($order['user_mail']); ?>" title="<?php echo $e($order['user_mail']); ?>"><?php echo $e($order['user_mail']); ?></a>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="许可域名"><span class="gb-admin-domain"><?php echo $e($order['domain']); ?></span></td>
                                    <td data-label="团型 / 金额">
                                        <div class="gb-admin-tier"><?php echo $size; ?> 人团</div>
                                        <div class="gb-admin-price"><em>¥</em><?php echo number_format((float)$order['amount'], 2); ?></div>
                                    </td>
                                    <td data-label="状态">
                                        <span class="gb-admin-badge <?php echo $statusClass; ?>"><?php echo $e($statusText); ?></span>
                                        <div class="gb-admin-progress-text">进度 <?php echo $paid; ?>/<?php echo $size; ?></div>
                                    </td>
                                    <td data-label="时间">
                                        <time class="gb-admin-time" datetime="<?php echo date('c', $time); ?>"><?php echo date('Y-m-d', $time); ?><span><?php echo date('H:i', $time); ?></span></time>
                                    </td>
                                    <td data-label="操作" class="gb-admin-actions">
                                        <?php if ($order['gb_status'] === 'success' && !$order['fulfilled']): ?>
                                            <form method="post" action="<?php echo $e($actionUrl); ?>">
                                                <input type="hidden" name="do" value="fulfill">
                                                <input type="hidden" name="order_no" value="<?php echo $e($order['order_no']); ?>">
                                                <button type="submit" class="gb-admin-btn is-primary">标记开通</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($order['deletable']): ?>
                                            <form method="post" action="<?php echo $e($actionUrl); ?>" class="gb-admin-delete" onsubmit="return confirm('确定删除该拼团订单？此操作不可恢复。');">
                                                <input type="hidden" name="do" value="delete">
                                                <input type="hidden" name="order_no" value="<?php echo $e($order['order_no']); ?>">
                                                <button type="submit" class="gb-admin-btn is-danger">删除</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ((!($order['gb_status'] === 'success' && !$order['fulfilled'])) && !$order['deletable']): ?>
                                            <span class="gb-admin-no-action">无需操作</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="gb-admin-empty-row gb-admin-search-empty" hidden><td colspan="8" class="gb-admin-empty">
                                <span class="gb-admin-empty-icon" aria-hidden="true">—</span>
                                <strong>没有匹配的订单</strong>
                            </td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</main>
<script>
(function () {
    var input = document.getElementById('gb-admin-search');
    if (!input) return;
    var rows = Array.prototype.slice.call(document.querySelectorAll('.gb-admin-table tbody tr[data-search]'));
    var empty = document.querySelector('.gb-admin-search-empty');
    var count = document.getElementById('gb-admin-result-count');
    input.addEventListener('input', function () {
        var keyword = input.value.trim().toLowerCase();
        var visible = 0;
        rows.forEach(function (row) {
            var matched = !keyword || (row.getAttribute('data-search') || '').toLowerCase().indexOf(keyword) !== -1;
            row.hidden = !matched;
            if (matched) visible++;
        });
        if (empty) empty.hidden = visible !== 0;
        if (count) count.textContent = keyword ? '显示 ' + visible + ' / ' + rows.length + ' 条' : '共 ' + rows.length + ' 条';
    });
}());
</script>
<?php
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/copyright.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/common-js.php';
include_once __TYPECHO_ROOT_DIR__ . $adminDir . '/footer.php';
?>
