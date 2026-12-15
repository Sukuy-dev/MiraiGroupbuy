<?php

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

$gb = MiraiGroupbuy_Core::pageContext();
$e = function ($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
};

$cfg = $gb['cfg'];
$tiers = $cfg['tiers'];
$methods = $gb['methods'];
$enabled = $gb['enabled'];
$defaultMethod = $gb['defaultMethod'];
$cheapest = null;
foreach ($tiers as $tier) {
    if ($cheapest === null || (float)$tier['price'] < (float)$cheapest['price']) {
        $cheapest = $tier;
    }
}
$assetVer = '4.2.1';

$renderOpenItem = function ($g) use ($e) {
    $size = (int)$g['size'];
    $count = (int)$g['count'];
    $pending = isset($g['pending']) ? (int)$g['pending'] : 0;
    $left = isset($g['left']) ? (int)$g['left'] : max(0, $size - $count);
    $percent = $size > 0 ? min(100, round($count / $size * 100)) : 0;
    $expireText = $g['expire_at'] > 0 ? date('m-d H:i', (int)$g['expire_at']) : '—';
    $progressText = '已拼 ' . $count . '/' . $size . ($pending > 0 ? ' · ' . $pending . ' 人待支付' : '');

    return '<article class="gb-plaza-card">'
        . '<div class="gb-plaza-top">'
        . '<div class="gb-plaza-leader"><img src="' . $e($g['leader_avatar']) . '" alt="" loading="lazy"><div><b>' . $e($g['leader']) . '</b><span>' . $size . ' 人团 · 已拼 ' . $count . ' 人</span></div></div>'
        . '<span class="gb-tag' . ($left === 1 ? ' gb-tag-hot' : '') . '">' . ($left === 1 ? '仅剩 1 个名额' : '剩 ' . $left . ' 个名额') . '</span>'
        . '</div>'
        . '<div class="gb-plaza-main">'
        . '<div class="gb-plaza-price"><em>¥</em>' . $e($g['price']) . '<span>/人</span></div>'
        . '<div class="gb-plaza-progress"><div class="gb-plaza-progress-meta"><span>' . $e($progressText) . '</span><b>' . $percent . '%</b></div>'
        . '<div class="gb-progress-bar" role="progressbar" aria-label="拼团进度" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $percent . '"><i style="width:' . $percent . '%"></i></div></div></div>'
        . '<div class="gb-plaza-bottom"><span class="gb-plaza-deadline">截止 ' . $e($expireText) . '</span>'
        . '<button type="button" class="gb-plaza-join" data-group="' . $e($g['group_id']) . '" aria-label="加入 ' . $e($g['leader']) . ' 发起的 ' . $size . ' 人团">参团</button></div>'
        . '</article>';
};

$renderMyItem = function ($o) use ($e) {
    $map = [
        'success'  => ['gb-status-success', '已成团'],
        'refunded' => ['gb-status-refunded', '已退款'],
        'pending'  => ['gb-status-pending', '待支付'],
        'paid'     => ['gb-status-paid', '拼团中'],
    ];
    $key = $map[$o['gb_status']] ?? $map[$o['status']] ?? ['gb-status-closed', '已关闭'];
    return '<li class="gb-my-item" data-group="' . $e($o['group_id']) . '">'
        . '<div class="gb-my-main">'
        . '<span class="gb-my-title">' . ($o['role'] === 'leader' ? '团长' : '成员') . ' · ' . (int)$o['size'] . '人团</span>'
        . '<span class="gb-my-meta">¥' . $e($o['amount']) . ' · ' . $e($o['domain']) . '</span>'
        . '</div>'
        . '<div class="gb-my-side">'
        . '<span class="gb-status ' . $key[0] . '">' . $key[1] . '</span>'
        . ($o['status'] === 'pending' ? '<button type="button" class="gb-my-link gb-my-pay" data-pay-order="' . $e($o['order_no']) . '" data-pay-amount="' . $e($o['amount']) . '">继续支付</button>' : '')
        . ($o['group_id'] !== '' ? '<button type="button" class="gb-my-link" data-group="' . $e($o['group_id']) . '">查看进度</button>' : '')
        . '</div>'
        . '</li>';
};

$this->need('header.php');
?>
<link rel="stylesheet" href="<?php echo $e($gb['assetsUrl']); ?>/groupbuy.css?v=<?php echo $e($assetVer); ?>">
<script type="application/json" id="gb-state"><?php echo $gb['jsState']; ?></script>

<article class="gt-article-main gb-page<?php echo $enabled ? '' : ' gb-page-disabled'; ?>">
    <?php if (!$enabled): ?>
        <div class="gb-notice" role="status">拼团活动暂未开放，请稍后再来。</div>
    <?php endif; ?>

    <header class="gb-hero">
        <span class="gb-eyebrow">GROUP BUYING · 限时拼团</span>
        <h1 class="gb-title"><?php echo $e($cfg['title']); ?></h1>
        <p class="gb-subtitle"><?php echo $e($cfg['subtitle']); ?></p>
    </header>

    <div class="gb-layout">
        <div class="gb-main">
            <section class="gb-card gb-order-card" aria-labelledby="gb-form-title">
                <div class="gb-card-head gb-form-head">
                    <h2 id="gb-form-title">参与拼团</h2>
                    <div class="gb-mode-switch" role="tablist" aria-label="参与方式">
                        <button type="button" class="gb-mode-btn is-active" data-mode="lead" role="tab" aria-selected="true">我要开团</button>
                        <button type="button" class="gb-mode-btn" data-mode="join" role="tab" aria-selected="false">参与现有团</button>
                    </div>
                </div>

                <form id="gb-form" novalidate>
                    <div class="gb-step" id="gb-target-step" hidden>
                        <div class="gb-step-label">选择拼团<span>从进行中的拼团里选一个，直接参团</span></div>
                        <div class="gb-target" id="gb-target-empty">
                            <span class="gb-member-avatar">?</span>
                            <div class="gb-target-main"><b>还没有选择拼团</b><span>点击右侧按钮，选择一个进行中的拼团</span></div>
                            <button type="button" class="gb-btn-ghost" id="gb-pick-open">选择拼团</button>
                        </div>
                        <div class="gb-target is-set" id="gb-target-set" hidden>
                            <img id="gb-target-avatar" alt="" loading="lazy">
                            <div class="gb-target-main"><b id="gb-target-title"></b><span id="gb-target-meta"></span></div>
                            <button type="button" class="gb-btn-ghost" id="gb-pick-change">更换</button>
                        </div>
                    </div>

                    <div class="gb-step" id="gb-tier-step">
                        <div class="gb-step-label">选择团型</div>
                        <div class="gb-tier-list" role="radiogroup" aria-label="团型">
                            <?php foreach ($tiers as $i => $tier):
                                $isCheapest = count($tiers) > 1 && (float)$tier['price'] === (float)$cheapest['price'];
                                $isDefault = $i === 0; ?>
                                <button type="button" class="gb-tier<?php echo $isDefault ? ' is-active' : ''; ?><?php echo $isCheapest ? ' is-best' : ''; ?>"
                                        role="radio" aria-checked="<?php echo $isDefault ? 'true' : 'false'; ?>"
                                        data-size="<?php echo (int)$tier['size']; ?>" data-price="<?php echo $e($tier['price']); ?>">
                                    <b><?php echo (int)$tier['size']; ?>人团</b>
                                    <span>¥<?php echo $e($tier['price']); ?></span>
                                    <em>/ 人</em>
                                    <?php if ($isCheapest): ?><i class="gb-tier-flag">最划算</i><?php elseif ($isDefault): ?><i class="gb-tier-flag gb-tier-flag-plain">推荐</i><?php endif; ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="gb-step">
                        <div class="gb-step-label">填写信息</div>
                        <div class="gb-fields">
                            <div class="gb-field">
                                <label for="gb-qq">QQ 号码 <i>*</i></label>
                                <input type="text" id="gb-qq" name="qq" inputmode="numeric" maxlength="11" autocomplete="off" placeholder="用于开通主题许可">
                                <p class="gb-field-hint">成团后管理员通过此 QQ 为您开通许可。</p>
                                <p class="gb-field-error" data-error="qq"></p>
                            </div>
                            <div class="gb-field">
                                <label for="gb-domain">站点域名 <i>*</i></label>
                                <input type="text" id="gb-domain" name="domain" autocomplete="off" spellcheck="false" placeholder="example.com">
                                <p class="gb-field-hint">每个名额仅可绑定一个域名。</p>
                                <p class="gb-field-error" data-error="domain"></p>
                            </div>
                        </div>
                    </div>

                    <div class="gb-step">
                        <div class="gb-step-label">
                            支付方式
                            <span class="gb-balance-line" id="gb-balance-line"<?php echo $gb['loggedIn'] && $gb['balance'] !== null ? '' : ' hidden'; ?>>
                                余额 ¥<b id="gb-balance"><?php echo $e($gb['balance']); ?></b>
                                <a href="<?php echo $e($gb['loginUrl']); ?>" target="_blank" rel="noopener">充值</a>
                            </span>
                        </div>
                        <div class="gb-method-list" role="radiogroup" aria-label="支付方式">
                            <?php foreach ($methods as $method): ?>
                                <label class="gb-method<?php echo $method['key'] === $defaultMethod ? ' is-active' : ''; ?>">
                                    <input type="radio" name="gb_method" value="<?php echo $e($method['key']); ?>"<?php echo $method['key'] === $defaultMethod ? ' checked' : ''; ?>>
                                    <?php if ($method['icon']): ?><img src="<?php echo $e($method['icon']); ?>" alt="" loading="lazy"><?php endif; ?>
                                    <span><?php echo $e($method['label']); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="gb-checkout">
                        <div class="gb-checkout-info">
                            <span id="gb-summary-tier">—</span>
                            <span class="gb-checkout-dot">·</span>
                            <span id="gb-summary-method">—</span>
                        </div>
                        <div class="gb-checkout-total">应付<strong><em>¥</em><span id="gb-summary-price">0.00</span></strong></div>
                        <button type="submit" class="gb-submit" id="gb-submit">立即支付开团</button>
                    </div>
                    <p class="gb-agreement">本次拼团活动详细规则请查阅 <a href="<?php echo $e(MiraiGroupbuy_Core::OFFICIAL_URL); ?>" target="_blank" rel="noopener noreferrer">拼团规则</a></p>
                </form>
            </section>

            <section class="gb-plaza" aria-labelledby="gb-plaza-title">
                <div class="gb-plaza-head">
                    <div>
                        <span class="gb-section-kicker"><i aria-hidden="true"></i> 正在进行</span>
                        <h2 id="gb-plaza-title">拼团广场</h2>
                        <p>选择心仪的团，与好友一起享受拼团价</p>
                    </div>
                    <button type="button" class="gb-refresh" id="gb-refresh" aria-label="刷新拼团广场" aria-controls="gb-open-list"><span aria-hidden="true">↻</span><span>刷新</span></button>
                </div>
                <div class="gb-plaza-grid" id="gb-open-list">
                    <?php foreach ($gb['openGroups'] as $g) echo $renderOpenItem($g); ?>
                </div>
                <p class="gb-empty" id="gb-open-empty"<?php echo empty($gb['openGroups']) ? '' : ' hidden'; ?>>暂无可加入的拼团，来当第一个开团的人吧。</p>
            </section>
        </div>

        <aside class="gb-aside">
            <section class="gb-card gb-mine-card" aria-labelledby="gb-mine-title">
                <div class="gb-card-head">
                    <h2 id="gb-mine-title">我的拼团</h2>
                    <span class="gb-card-sub"><?php echo $gb['loggedIn'] ? $e($gb['userName']) : ''; ?></span>
                </div>
                <?php if (!$gb['loggedIn']): ?>
                    <p class="gb-empty">登录后显示您的拼团记录。</p>
                <?php elseif (empty($gb['myOrders'])): ?>
                    <ul class="gb-my-list" id="gb-my-list"></ul>
                    <p class="gb-empty" id="gb-my-empty">您还没有拼团记录。</p>
                <?php else: ?>
                    <ul class="gb-my-list" id="gb-my-list">
                        <?php foreach ($gb['myOrders'] as $o) echo $renderMyItem($o); ?>
                    </ul>
                    <p class="gb-empty" id="gb-my-empty" hidden>您还没有拼团记录。</p>
                <?php endif; ?>
            </section>

            <section class="gb-card gb-group-card" aria-labelledby="gb-group-title">
                <div class="gb-card-head"><h2 id="gb-group-title">通知</h2></div>
                <p class="gb-group-description">成团后请加入官方 QQ 群，联系群主或管理员，并提供团号与许可域名。</p>
                <div class="gb-group-action">
                    <span>QQ 群 <b><?php echo $e(MiraiGroupbuy_Core::QQ_GROUP); ?></b></span>
                    <a href="<?php echo $e(MiraiGroupbuy_Core::QQ_GROUP_URL); ?>" target="_blank" rel="noopener noreferrer">加入 QQ 群</a>
                </div>
                <p class="gb-group-safe">请认准本页面入口，谨防陌生私聊、转账及索要验证码。</p>
            </section>

            <section class="gb-card gb-rules-card" aria-labelledby="gb-rules-title">
                <div class="gb-card-head"><h2 id="gb-rules-title">拼团规则</h2></div>
                <ul class="gb-rules">
                    <li><b>成团即开通</b>人数达到团型要求即成团，管理员将使用您填写的 QQ 开通主题许可。</li>
                    <li><b>自动退款</b>开团后 <?php echo (int)$cfg['expire_hours']; ?> 小时内未成团，已付款项自动退回账户余额。</li>
                    <li><b>随时提现</b>退回的余额可在个人中心随时申请提现。</li>
                    <li><b>名额有限</b>成团后到达的付款将原路退回余额；每个域名同一时间只能参与一个拼团。</li>
                </ul>
            </section>
        </aside>
    </div>
</article>

<script src="<?php echo $e($gb['assetsUrl']); ?>/groupbuy.js?v=<?php echo $e($assetVer); ?>"></script>
<?php $this->need('footer.php'); ?>