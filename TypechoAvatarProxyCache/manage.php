<?php

/*
 * 头像缓存 - 后台面板
 *
 * 通过 admin/extending.php?panel=TypechoAvatarProxyCache/manage.php 加载。
 * 进入本页会顺带强制清理一次过期缓存，并提供手动清理 / 清空的入口。
 * 这里可以直接使用 admin/common.php 初始化好的
 * $options / $user / $security / $request / $response / $menu。
 */

if (!defined('__TYPECHO_ROOT_DIR__') || !defined('__TYPECHO_ADMIN__')) {
    exit;
}

use TypechoPlugin\TypechoAvatarProxyCache\Plugin;

/** 只有管理员可以访问 */
if (!$user->pass('administrator', true)) {
    $response->goBack();
    exit;
}

$pluginClass = Plugin::class;
$panelUrl = Plugin::panelUrl();

/**
 * CSRF token
 *
 * 表单提交目标和当前页面是同一个地址，所以用 getRequestUrl() 生成、
 * 也用 getRequestUrl() 校验，两端必然一致（参照 PageViews 等插件的做法）。
 * 同时兼容 Typecho 内置的"按来源页校验"约定。
 */
$csrfToken = $security->getToken($request->getRequestUrl());

$tokenValid = static function () use ($request, $security, $csrfToken): bool {
    $token = (string) $request->get('_');

    if ('' === $token) {
        return false;
    }

    if (hash_equals($csrfToken, $token)) {
        return true;
    }

    $referer = $request->getReferer();

    return null !== $referer && hash_equals($security->getToken($referer), $token);
};

if ($request->isPost()) {
    if (!$tokenValid()) {
        $response->goBack();
        exit;
    }

    $do = (string) $request->get('do');

    if ('cleanup' === $do) {
        $deleted = $pluginClass::cleanup(100000);
        \Widget\Notice::alloc()->set(_t('已清理 %d 个过期缓存文件', $deleted), 'success');
    } elseif ('flush' === $do) {
        $deleted = $pluginClass::flush();
        \Widget\Notice::alloc()->set(_t('已清空全部缓存，共删除 %d 个文件', $deleted), 'success');
    } elseif ('clearFallback' === $do) {
        $pluginClass::clearFallback();
        \Widget\Notice::alloc()->set(_t('降级提示已清除'), 'success');
    } elseif ('checkVersion' === $do) {
        $state = $pluginClass::checkDicebearVersion(true);

        if ('' !== $state['version']) {
            \Widget\Notice::alloc()->set(_t('已探测到兜底头像的最新版本：%s', $state['version']), 'success');
        } else {
            \Widget\Notice::alloc()->set(
                _t('无法探测最新版本（兜底头像地址不可达或未返回版本清单），已保留当前版本'),
                'error'
            );
        }
    }

    // PRG：提交后重定向，避免刷新页面时重复执行清理
    $response->redirect($panelUrl);
    exit;
}

/** 进入面板时无条件清理一次，保证这里看到的统计是准的 */
$pluginClass::maybeCleanup(true);

/** 自动跟随官方版本时，按探测间隔在这里补一次探测（前台请求永远不会触发网络探测） */
$pluginClass::maybeCheckDicebearVersion();

$settings = $pluginClass::settings();
$fallback = $pluginClass::fallbackInfo();
$stats = $pluginClass::stats();
$cacheDir = $pluginClass::cacheDir();
$diagnostics = $pluginClass::diagnostics();
$settingsUrl = Plugin::adminUrl('options-plugin.php?config=' . urlencode(Plugin::NAME));

$dicebearPinnedVersion = $pluginClass::dicebearPinnedVersion();
$dicebearVersion = $pluginClass::dicebearVersion();
$dicebearVersionState = $pluginClass::dicebearVersionState();
$dicebearAnimationStatus = $pluginClass::dicebearAnimationStatus();
$dicebearSampleUrl = $pluginClass::dicebearSampleUrl();

/** 字节数转可读大小 */
$humanSize = static function (int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB'];
    $index = 0;

    while ($bytes >= 1024 && $index < count($units) - 1) {
        $bytes /= 1024;
        $index++;
    }

    return round($bytes, $index > 0 ? 2 : 0) . ' ' . $units[$index];
};

include __TYPECHO_ROOT_DIR__ . '/admin/header.php';
include __TYPECHO_ROOT_DIR__ . '/admin/menu.php';
?>
<main class="main">
    <div class="body container">
        <?php include __TYPECHO_ROOT_DIR__ . '/admin/page-title.php'; ?>

        <?php if (null !== $fallback): ?>
            <div class="message notice">
                <p><strong><?php _e('最近有头像回源失败，已自动降级'); ?></strong></p>
                <p class="description">
                    <?php _e('时间：'); ?><?php echo htmlspecialchars(
                        gmdate('Y-m-d H:i:s', $fallback['time'] + (int) $options->timezone)
                    ); ?><br>
                    <?php _e('累计降级次数：'); ?><?php echo (int) $fallback['count']; ?> <?php _e('次'); ?><br>
                    <?php _e('最近一次的输出方式：'); ?>
                    <?php echo 'placeholder' === $fallback['reason']
                        ? _t('空白占位图（所有头像源与兜底头像都失败，且没有可用的过期缓存）')
                        : _t('继续使用过期缓存（所有头像源与兜底头像都失败）'); ?>
                </p>
                <p class="description">
                    <?php _e('通常是头像源不可达（网络不通或被拦截）导致的，插件不会让页面出现破损图片，'
                        . '源恢复后会自动回到正常缓存。如果长时间持续出现，请检查「定义头像源」'
                        . '与「兜底头像地址」在当前服务器上是否可以访问。'); ?>
                </p>
                <form method="post" action="<?php echo htmlspecialchars($panelUrl); ?>">
                    <input type="hidden" name="_"
                           value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <button type="submit" name="do" value="clearFallback" class="btn btn-s">
                        <?php _e('知道了，清除提示'); ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>

        <div class="row typecho-page-main" role="main">
            <div class="col-mb-12 col-tb-8">
                <?php if (!$diagnostics['writable'] && '1' === $settings['cacheEnabled']): ?>
                    <div class="message error">
                        <p><strong><?php _e('缓存目录不可写，插件当前以「纯代理」模式运行'); ?></strong></p>
                        <p><?php echo htmlspecialchars($diagnostics['hint']); ?></p>
                        <p class="description">
                            <?php _e('路径：'); ?><code><?php echo htmlspecialchars($diagnostics['dir']); ?></code><br>
                            <?php _e('目录属主：'); ?><?php echo htmlspecialchars(
                                '' !== $diagnostics['owner'] ? $diagnostics['owner'] : '未知'
                            ); ?><br>
                            <?php _e('PHP 运行用户：'); ?><?php echo htmlspecialchars(
                                '' !== $diagnostics['phpUser'] ? $diagnostics['phpUser'] : '未知'
                            ); ?>
                        </p>
                        <p class="description">
                            <?php _e('纯代理模式下头像仍能正常显示，但每次访问都要回源头像源，'
                                . '无法享受缓存加速。修好目录权限后本提示会自动消失，无需重新启用插件。'); ?>
                        </p>
                    </div>
                <?php endif; ?>

                <h3><?php _e('缓存概况'); ?></h3>

                <table class="typecho-list-table">
                    <tbody>
                    <tr>
                        <th width="30%"><?php _e('已缓存头像'); ?></th>
                        <td><?php echo (int) $stats['files']; ?> <?php _e('个'); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('其中已过期'); ?></th>
                        <td><?php echo (int) $stats['expired']; ?> <?php _e('个'); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('占用磁盘'); ?></th>
                        <td><?php echo htmlspecialchars($humanSize((int) $stats['bytes'])); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('缓存有效期'); ?></th>
                        <td>
                            <?php echo (int) $settings['ttl']; ?> <?php _e('秒'); ?>
                            <small>（<?php echo round(((int) $settings['ttl']) / 86400, 1); ?> <?php _e('天'); ?>）</small>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('回源超时'); ?></th>
                        <td><?php echo (int) $settings['timeout']; ?> <?php _e('秒'); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('头像源'); ?></th>
                        <td><?php echo htmlspecialchars($settings['servers']); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('兜底头像地址'); ?></th>
                        <td>
                            <code><?php echo htmlspecialchars($settings['dicebearUrl']); ?></code>
                            <small>（<?php echo null !== $dicebearPinnedVersion
                                ? _t('地址里写死了版本，固定使用该版本')
                                : _t('地址里没有版本，自动跟随官方最新'); ?>）</small>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('兜底头像版本'); ?></th>
                        <td>
                            <code><?php echo htmlspecialchars($dicebearVersion); ?></code>
                            <?php if (null !== $dicebearPinnedVersion): ?>
                                <small>（<?php _e('固定版本，不参与自动探测；删掉地址末尾的 /版本 即恢复自动跟随'); ?>）</small>
                            <?php elseif ($dicebearVersionState['checked'] > 0
                                && '' === $dicebearVersionState['version']): ?>
                                <small>（<?php _e('自动跟随官方最新：上次探测未成功，暂时使用插件内置版本'); ?>）</small>
                            <?php elseif ($dicebearVersionState['checked'] > 0): ?>
                                <small>（<?php _e('自动跟随官方最新，探测于'); ?>
                                    <?php echo htmlspecialchars(gmdate(
                                        'Y-m-d H:i:s',
                                        $dicebearVersionState['checked'] + (int) $options->timezone
                                    )); ?>）</small>
                            <?php else: ?>
                                <small>（<?php _e('自动跟随官方最新：尚未探测，进入本页时会自动探测一次'); ?>）</small>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('兜底头像样式'); ?></th>
                        <td>
                            <code><?php echo htmlspecialchars($settings['dicebearStyle']); ?></code>
                            <small>（<?php _e('可用样式见'); ?>
                                <a href="https://www.dicebear.com/styles/" target="_blank"
                                   rel="noopener noreferrer">dicebear.com/styles</a>）
                            </small>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('兜底头像动画'); ?></th>
                        <td>
                            <?php echo $dicebearAnimationStatus['enabled'] ? _t('开启') : _t('关闭'); ?>
                            <?php if ($dicebearAnimationStatus['enabled'] && !$dicebearAnimationStatus['supported']): ?>
                                <small>（<?php _e('当前版本'); ?>
                                    <?php echo htmlspecialchars($dicebearAnimationStatus['version']); ?>
                                    <?php _e('不支持动画，需要 11.x 及以上，实际请求不会带 animation 参数'); ?>）
                                </small>
                            <?php elseif ($dicebearAnimationStatus['enabled']): ?>
                                <small>（<?php _e('请求已带 animation=true；是否有动画取决于样式本身，如 waves、gaze-3d、critters'); ?>）</small>
                            <?php else: ?>
                                <small>（<?php _e('请求不带 animation 参数，兜底头像保持静态'); ?>）</small>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('兜底请求地址'); ?></th>
                        <td>
                            <code style="word-break:break-all;"><a
                                    href="<?php echo htmlspecialchars($dicebearSampleUrl); ?>"
                                    target="_blank" rel="noopener noreferrer"><?php
                                    echo htmlspecialchars($dicebearSampleUrl); ?></a></code>
                            <p class="description">
                                <?php _e('实际请求由「地址 + 版本 + 样式」拼成，版本号是 DiceBear 官方要求的路径组成部分；'
                                    . '开启动画时会追加 animation=true。'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php _e('缓存开关'); ?></th>
                        <td><?php echo '1' === $settings['cacheEnabled']
                                ? _t('开启')
                                : _t('关闭（纯代理，每次请求都回源头像源，不读写缓存文件）'); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('自动清理'); ?></th>
                        <td><?php echo '1' === $settings['autoCleanup']
                                ? _t('开启（每次请求 %d%% 概率）', (int) $settings['cleanupRatio'])
                                : _t('关闭'); ?></td>
                    </tr>
                    <tr>
                        <th><?php _e('缓存目录'); ?></th>
                        <td><code><?php echo htmlspecialchars($cacheDir); ?></code></td>
                    </tr>
                    </tbody>
                </table>

                <h3><?php _e('手动维护'); ?></h3>

                <form method="post" action="<?php echo htmlspecialchars($panelUrl); ?>">
                    <input type="hidden" name="_"
                           value="<?php echo htmlspecialchars($csrfToken); ?>">
                    <ul class="typecho-option">
                        <li>
                            <label class="typecho-label"><?php _e('清理操作'); ?></label>
                            <button type="submit" name="do" value="cleanup" class="btn primary">
                                <?php _e('清理过期缓存'); ?>
                            </button>
                            <button type="submit" name="do" value="flush" class="btn"
                                    onclick="return confirm('<?php echo htmlspecialchars(
                                        _t('确定要清空全部头像缓存吗？清空后首次访问会重新从头像源下载，首屏可能变慢。')
                                    ); ?>');">
                                <?php _e('清空全部缓存'); ?>
                            </button>
                            <p class="description">
                                <?php _e('「清理过期缓存」只删除已超过有效期的文件；「清空全部缓存」会删除所有头像，'
                                    . '之后访问时重新下载。'); ?>
                            </p>
                        </li>
                        <li>
                            <label class="typecho-label"><?php _e('兜底头像版本'); ?></label>
                            <button type="submit" name="do" value="checkVersion" class="btn">
                                <?php _e('检测官方最新版本'); ?>
                            </button>
                            <p class="description">
                                <?php _e('会向「兜底头像地址」探测当前支持的最新版本线（官方 /11.x/ 会返回版本下的样式清单，'
                                    . '据此判断版本是否存在），结果写入缓存目录的 <code>.dicebear-version.json</code>。'
                                    . '地址里没有写版本时，探测结果就是实际使用的版本；'
                                    . '地址里写死了版本时，这里只是告诉你官方最新到哪一版，实际仍用你写的版本。'
                                    . '自部署实例不支持版本清单接口时可能探测不到，此时按地址或插件内置版本使用。'); ?>
                            </p>
                        </li>
                    </ul>
                </form>
            </div>

            <div class="col-mb-12 col-tb-4">
                <h3><?php _e('使用说明'); ?></h3>

                <ul class="typecho-option">
                    <li>
                        <p class="description">
                            <?php _e('插件启用后，Typecho 请求的头像地址会被自动改写为本站的'
                                . ' <code>/gravatar-cache/</code> 地址，评论头像、作者头像与后台头像一起生效，'
                                . '无需修改主题。'); ?>
                        </p>
                    </li>
                    <li>
                        <p class="description">
                            <?php _e('头像第一次被访问时会从设置的头像源下载并缓存到本地；'
                                . '之后所有访客都直接由本站返回，不再依赖头像源的连通性。'); ?>
                        </p>
                    </li>
                    <li>
                        <p class="description">
                            <?php _e('缓存过期后不会立刻删除，而是等清理动作回收，之后有人再访问该头像时才重新回源。1.前台请求：按设置的概率触发，单次上限 500 个文件；2.进入此面板：自动触发一次，单次上限 500 个文件；3.点击「清理过期缓存」按钮：单次上限 100000 个文件；'); ?>
                        </p>
                    </li>
                    <li>
                        <p class="description">
                            <a href="<?php echo htmlspecialchars($settingsUrl); ?>"><?php _e('修改插件设置'); ?></a>
                        </p>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</main>
<?php include __TYPECHO_ROOT_DIR__ . '/admin/common-js.php'; ?>
<?php include __TYPECHO_ROOT_DIR__ . '/admin/footer.php'; ?>
