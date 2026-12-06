<?php

/*
 * 头像缓存代理
 *
 * 公共 Gravatar 源在国内访问很不稳定，评论头像经常加载失败或长时间白屏。
 * 本插件把头像改由自己的站点代理输出，并在服务器本地缓存一份：
 * 浏览器只跟本站通信，头像按用户定义的源列表依次回源，全部失败时用 DiceBear 兜底。
 *
 * 工作方式：
 * 1. 启用时向 Typecho 路由表注册 /gravatar-cache/[hash] 路由，由插件自带的
 *    Widget 直接输出图片字节，头像地址因此完全落在本站域名下。
 * 2. 在请求早期定义 __TYPECHO_GRAVATAR_PREFIX__ 常量，把内核
 *    Typecho\Common::gravatarUrl() 生成的地址整体改写到本站路由，
 *    于是前台评论头像、文章作者头像、后台用户头像一起生效，主题无需改动。
 * 3. 图片按 两级目录 + md5 落盘，元数据（MIME、过期时间）存同名 json。
 *
 * 过期与清理：
 * - 每个缓存文件自带过期时间，读取时判断，过期后回源刷新（惰性过期）。
 * - 前台请求按概率、后台面板每次进入时触发一次轻量清理，删除过期文件，
 *   保证长期不会被访问的头像不会一直占着磁盘。
 */

namespace TypechoPlugin\TypechoAvatarProxyCache;

use Typecho\Common;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget\Helper\Form;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 头像代理本地缓存
 *
 * @package TypechoAvatarProxyCache
 * @author 萧俊介
 * @version 2.3.2
 * @link https://www.alrcly.com/post/avatar-proxy-cache.html
 * @since 1.3.0
 */
class Plugin implements PluginInterface
{
    /**
     * 插件标识：同时用作路由名、缓存目录名、设置项名
     * 如果改了插件目录名，这里要一起改
     */
    public const NAME = 'TypechoAvatarProxyCache';

    /**
     * 路由表中本插件的路由名
     */
    public const ROUTE_NAME = 'gravatar_cache';

    /**
     * 头像路由的路径模板
     *
     * 只匹配恰好 32 位的字母数字，也就是 md5 的长度：
     * 路径不合法的请求直接 404，不会被用来灌缓存。
     */
    public const ROUTE_URL = '/gravatar-cache/[hash:alpha:32]';

    /**
     * 空邮箱时的兜底路由
     *
     * 评论没有填邮箱时，内核 gravatarUrl() 不会追加 hash，
     * 生成的是 /gravatar-cache/?s=64。这条路由负责接住这种请求，
     * 统一按 md5('') 缓存一张默认头像，不会造成缓存膨胀。
     *
     * 注意这里不能写成 '/gravatar-cache/'：Typecho 解析路由时会
     * rtrim($regx, '/')，末尾带斜杠的纯路径会被破坏成非法正则。
     * 写成不带斜杠的形式，生成的正则同时匹配带斜杠与不带斜杠两种访问。
     */
    public const ROUTE_EMPTY_URL = '/gravatar-cache';

    /**
     * 兜底路由名
     */
    public const ROUTE_EMPTY_NAME = 'gravatar_cache_empty';

    /**
     * 空邮箱对应的方法，与 md5('') 一致
     */
    public const EMPTY_HASH = 'd41d8cd98f00b204e9800998ecf8427e';

    /**
     * 默认头像源列表，逗号分隔，按填写顺序依次尝试
     *
     * 默认用 WeAvatar（https://weavatar.com），接口与 Gravatar 兼容：
     * https://weavatar.com/avatar/<hash>?d=404
     */
    public const DEFAULT_SERVERS = 'https://weavatar.com';

    /**
     * DiceBear 兜底头像的默认样式
     */
    public const DEFAULT_DICEBEAR_STYLE = 'waves';

    /**
     * DiceBear 兜底头像的默认地址（官方 API 主机，**不含版本号**）
     *
     * DiceBear 的接口路径是 /{版本}/{样式}/{格式}，版本号是路径的一部分，
     * 且官方要求必须带上。默认值不带版本，含义是「自动跟随官方最新」；
     * 设置里在末尾加 /N.x 即变成「固定使用该版本」。
     */
    public const DEFAULT_DICEBEAR_URL = 'https://api.dicebear.com';

    /**
     * 插件内置的最新 DiceBear 大版本
     *
     * 官方发布新大版本时改这一处（并往 DICEBEAR_KNOWN_VERSIONS 里补一行）。
     * 自动跟随时，即使插件没更新也能靠探测追上官方新版本，
     * 这个常量只是探测起点与探测结果缺失时的兜底值。
     */
    public const DICEBEAR_LATEST_VERSION = '11.x';

    /**
     * 已知可用的 DiceBear 版本前缀（由新到旧）
     *
     * 官方文档：Every prefix from 5.x to 11.x still answers。
     * 版本线被官方下线（返回 404）时，回源会按这个列表依次降级。
     */
    public const DICEBEAR_KNOWN_VERSIONS = ['11.x', '10.x', '9.x', '8.x', '7.x', '6.x', '5.x'];

    /**
     * 自动跟随官方版本时的探测间隔（秒），默认 7 天
     */
    private const DICEBEAR_VERSION_TTL = 604800;

    /**
     * 探测失败后多久再试（秒）
     */
    private const DICEBEAR_VERSION_RETRY = 86400;

    /**
     * 向上探测时最多跨几个大版本
     *
     * 官方从 11.x 直接跳到 13.x 也能追上，同时把探测请求数限制在常数级。
     */
    private const DICEBEAR_VERSION_LOOKAHEAD = 3;

    /**
     * 兜底头像最多尝试几个版本线（当前版本 + 降级）
     */
    private const DICEBEAR_VERSION_ATTEMPTS = 3;

    /**
     * 历史版本用过、现在已经删除的设置项
     *
     * Typecho 的插件设置页会把 options 里保存的**所有**键无条件回填到表单：
     * Widget\Plugins\Config::config() 中 `$form->getInput($key)->value($val)`，
     * 只要数据库里残留一个表单上已不存在的键，打开设置页就是
     * "Call to a member function value() on null" 致命错误，且升级不会自动清理。
     * 所以渲染表单前必须先把这些键从内存配置里摘掉。
     */
    private const LEGACY_SETTINGS = [
        'server',            // 单头像源（已改为 servers）
        'enable',            // 旧版启用开关（已改为启用/禁用插件）
        'stale',             // 旧版过期降级开关（已固定为继续用过期缓存）
        'dicebearVersion',   // 已合并进 dicebearUrl 的版本路径
        'dicebearAutoVersion', // 已合并进 dicebearUrl（带不带版本即自动/固定）
    ];

    /**
     * 缓存目录名（位于插件目录内）
     */
    private const CACHE_DIR = 'cache';

    /**
     * 回源失败后的冷却时间（秒）
     *
     * gravatar.com 挂掉时，如果不做冷却，每个头像请求都会白等一次超时，
     * 一页几十个评论就会把页面拖到几十秒。失败后短时间内直接走缓存/占位图。
     */
    private const FAIL_COOLDOWN = 60;

    /**
     * Gravatar 官方允许的尺寸上限
     */
    private const MAX_SIZE = 2048;

    /**
     * 允许的评级
     */
    private const RATINGS = ['G', 'PG', 'R', 'X'];

    /**
     * 允许的内置默认头像关键字
     */
    private const DEFAULT_KEYWORDS = [
        'mm', 'mp', 'identicon', 'monsterid', 'wavatar', 'retro', 'robohash', 'blank', '404'
    ];

    /**
     * 请求内的设置缓存
     */
    private static ?array $settings = null;

    /**
     * 本次请求是否已经执行过清理
     */
    private static bool $cleaned = false;

    /**
     * 缓存目录诊断结果（每次请求只算一次）
     */
    private static ?array $diagnostics = null;

    /**
     * DiceBear 版本探测结果缓存（每次请求只读一次文件）
     */
    private static ?array $dicebearState = null;

    /**
     * 启用插件
     *
     * 注意：缓存目录不可写时**不能**让启用失败。
     * 目录权限属于部署环境问题，而插件即使写不了缓存，
     * 也仍然可以作为纯代理正常工作（只是每次都回源）。
     * 所以这里只做尝试创建，结果留到后台面板提示用户修。
     *
     * @throws \Typecho\Plugin\Exception
     */
    public static function activate()
    {
        self::ensureCacheDir();
        self::writeCacheGuard();
        self::registerRoute();
        self::registerPanel();
        self::registerHooks();

        // 启用那一刻先清一次，把上次停用期间留下的过期文件处理掉
        self::maybeCleanup(true);
    }

    /**
     * 禁用插件
     *
     * 只撤掉路由、面板和钩子，缓存文件保留：
     * 重新启用后立刻就有头像可用，不必再回源下载一遍。
     */
    public static function deactivate()
    {
        self::removeRoute();
        self::removePanel();
    }

    /**
     * 生成后台地址
     *
     * Widget\Options::adminUrl() 是模板里用的「输出型」助手：它把地址直接 echo 出去，
     * 没有返回值。拿它做字符串拼接只会得到 null —— 轻则链接变成空地址（点了跳回当前页），
     * 重则在表单渲染前把一串地址打在页面顶部，把后台 UI 弄乱。
     * 所以这里统一用 adminUrl 属性拼接，并顺手规整掉结尾多余的斜杠。
     *
     * @param string $path 相对后台目录的路径，可以带查询串
     * @return string
     */
    public static function adminUrl(string $path = ''): string
    {
        $base = rtrim((string) \Widget\Options::alloc()->adminUrl, '/');

        return '' === $path ? $base . '/' : $base . '/' . ltrim($path, '/');
    }

    /**
     * 本插件后台面板的地址
     *
     * 与 Helper::addPanel() 登记的地址完全一致：extending.php?panel={urlencode(PANEL_FILE)}，
     * 这样设置页里的跳转链接、面板自身的表单提交与重定向都指向同一个地址。
     *
     * @return string
     */
    public static function panelUrl(): string
    {
        return self::adminUrl('extending.php?panel=' . urlencode(self::PANEL_FILE));
    }

    /**
     * 插件设置
     *
     * @param Form $form
     */
    public static function config(Form $form)
    {
        $servers = new \Typecho\Widget\Helper\Form\Element\Text(
            'servers',
            null,
            self::DEFAULT_SERVERS,
            _t('定义头像源'),
            _t('头像按这里填写的顺序依次获取，成功一个就停止，多个源用英文逗号 , 分隔，例如：'
                . self::DEFAULT_SERVERS
                . '。全部失败时用 DiceBear 按邮箱生成一张兜底头像，保证图片永远可显示。')
        );
        $form->addInput($servers);

        // 说明里展示「自动跟随」当前会用到的版本（探测结果优先，没有就用插件内置）
        $versionState = self::dicebearVersionState();
        $autoVersionHint = '' !== $versionState['version']
            ? $versionState['version'] : self::DICEBEAR_LATEST_VERSION;

        $dicebearUrl = new \Typecho\Widget\Helper\Form\Element\Text(
            'dicebearUrl',
            null,
            self::DEFAULT_DICEBEAR_URL,
            _t('兜底头像地址'),
            _t('所有头像源都失败时用它生成兜底头像。只能填主机名，版本可选，两种写法对应两种行为：'
                . '① %s —— 不带版本，自动跟随 DiceBear 官方最新大版本（当前为 %s）；'
                . '② %s —— 带版本，固定使用该版本，官方升版也不会跟随。'
                . 'DiceBear 的接口路径是 /{版本}/{样式}/{格式}，版本号是路径的一部分、必须有，'
                . '写成第 ① 种时由插件自动补上。'
                . '自部署 DiceBear 时填自部署地址，例如 https://dicebear.example.com。'
                . '想从「固定」改回「自动跟随」，删掉地址末尾的 /版本 即可；'
                . '改动地址或版本后，已缓存的兜底头像会按新地址重新获取。',
                self::DEFAULT_DICEBEAR_URL,
                $autoVersionHint,
                self::DEFAULT_DICEBEAR_URL . '/' . self::DICEBEAR_LATEST_VERSION)
        );
        $form->addInput($dicebearUrl);

        $dicebearStyle = new \Typecho\Widget\Helper\Form\Element\Text(
            'dicebearStyle',
            null,
            self::DEFAULT_DICEBEAR_STYLE,
            _t('兜底头像样式'),
            _t('所有头像源都获取失败时使用的兜底头像样式，默认 waves。'
                . '可用样式见 https://www.dicebear.com/styles/。')
        );
        $form->addInput($dicebearStyle);

        $dicebearAnimation = new \Typecho\Widget\Helper\Form\Element\Radio(
            'dicebearAnimation',
            ['1' => _t('开启'), '0' => _t('关闭')],
            '0',
            _t('兜底头像动画'),
            _t('开启后会给兜底地址追加 animation=true，有动画的样式（如 waves、gaze-3d、critters）会动起来；'
                . '是否有动画取决于样式本身，不支持的样式即使开启也不会有变化。'
                . '只有 SVG 格式才有动画，插件请求的正是 SVG；DiceBear 从 11.x 起才支持该参数，'
                . '地址里固定 10.x 或更低版本时参数会被忽略。'
                . '动画 SVG 体积明显更大（部分样式可达静态版的数倍），所以默认关闭。')
        );
        $form->addInput($dicebearAnimation);

        $timeout = new \Typecho\Widget\Helper\Form\Element\Number(
            'timeout',
            null,
            '3',
            _t('回源超时（秒）'),
            _t('向头像源请求时最多等待的秒数，默认 3 秒。头像源不稳定时，调小可以更快查找下一个源。')
        );
        $timeout->addRule('isInteger', _t('回源超时必须是整数'));
        $form->addInput($timeout);

        $cacheEnabled = new \Typecho\Widget\Helper\Form\Element\Radio(
            'cacheEnabled',
            ['1' => _t('开启'), '0' => _t('关闭')],
            '1',
            _t('缓存开关'),
            _t('开启后，头像第一次被请求时下载并缓存到本地，之后由本站直接输出，'
                . '访客不再依赖头像源的连通性；关闭后不读也不写任何头像缓存文件，'
                . '每次请求都回源头像源（相当于纯代理），不占磁盘，但页面会明显变慢，'
                . '头像源不可用时只能显示兜底头像。')
        );
        $form->addInput($cacheEnabled);

        $cachePath = new \Typecho\Widget\Helper\Form\Element\Text(
            'cachePath',
            null,
            '',
            _t('缓存目录'),
            _t('留空表示使用插件目录下的 cache/。如果提示目录不可写'
                . '（常见于 1Panel、宝塔这类 Docker 部署，插件目录属主与 PHP 运行用户不一致），'
                . '可以改成站点内任意可写目录，例如 usr/cache/gravatar；'
                . '也可以直接填绝对路径。目录不需要预先存在，插件会自动创建。'
                . '缓存开关关闭时该目录只用于存放回源失败标记。')
        );
        $form->addInput($cachePath);

        $ttl = new \Typecho\Widget\Helper\Form\Element\Number(
            'ttl',
            null,
            '604800',
            _t('缓存有效期（秒）'),
            _t('超过这个时长后重新回源获取一次，默认 604800 秒（7 天）。'
                . '建议不要小于 86400（1 天），否则回源次数会明显变多。'
                . '仅在缓存开关开启时生效。')
        );
        $ttl->addRule('isInteger', _t('缓存有效期必须是整数'));
        $form->addInput($ttl);

        $panelUrl = htmlspecialchars(self::panelUrl());

        $cleanup = new \Typecho\Widget\Helper\Form\Element\Radio(
            'autoCleanup',
            ['1' => _t('开启'), '0' => _t('关闭')],
            '1',
            _t('自动清理过期缓存'),
            _t('开启后，前台请求会按下面的概率触发一次过期文件清理；'
                . '进入后台插件面板时也会无条件清理一次。关闭后只能手动在'
                . '<a href="%s" target="_blank">面板</a>里清理。', $panelUrl)
        );
        $form->addInput($cleanup);

        $ratio = new \Typecho\Widget\Helper\Form\Element\Number(
            'cleanupRatio',
            null,
            '5',
            _t('清理触发概率（%）'),
            _t('每次前台请求执行清理的概率，默认 5 表示 5%。建议保持在 1~10 之间：'
                . '太高会频繁扫描目录，太低则过期文件清得不及时。')
        );
        $ratio->addRule('isInteger', _t('清理概率必须是整数'));
        $form->addInput($ratio);
    }

    /**
     * 个人设置：本插件不需要
     *
     * @param Form $form
     */
    public static function personalConfig(Form $form)
    {
    }

    /**
     * 保存设置前的校验
     *
     * 返回非空字符串表示校验失败并展示提示，返回 null 表示通过。
     *
     * @param array $settings
     * @return string|null
     */
    public static function configCheck(array $settings): ?string
    {
        // 缓存关闭时不写缓存，有效期填什么都不影响运行，不再拦着保存
        $caching = !isset($settings['cacheEnabled']) || '1' === (string) $settings['cacheEnabled'];

        if ($caching && isset($settings['ttl']) && (int) $settings['ttl'] < 60) {
            return _t('缓存有效期不能小于 60 秒');
        }

        if (isset($settings['timeout']) && (int) $settings['timeout'] < 1) {
            return _t('回源超时必须大于 0 秒');
        }

        if (isset($settings['cleanupRatio'])) {
            $ratio = (int) $settings['cleanupRatio'];

            if ($ratio < 0 || $ratio > 100) {
                return _t('清理概率必须在 0 ~ 100 之间');
            }
        }

        if (isset($settings['servers'])) {
            foreach (self::splitServers((string) $settings['servers']) as $server) {
                if (!preg_match('#^https?://[^/\s]+$#i', $server)) {
                    return _t('头像源地址格式不正确：' . htmlspecialchars($server));
                }
            }
        }

        if (isset($settings['dicebearStyle'])
            && !preg_match('/^[A-Za-z0-9_-]+$/', trim((string) $settings['dicebearStyle']))) {
            return _t('兜底头像样式只能包含字母、数字、下划线和连字符');
        }

        if (isset($settings['dicebearUrl']) && '' !== trim((string) $settings['dicebearUrl'])) {
            $dicebearUrl = rtrim(trim((string) $settings['dicebearUrl']), '/');

            // 只接受「主机」或「主机 + /N.x」：
            // 不带版本 = 自动跟随官方最新，带版本 = 固定使用该版本。
            if (!preg_match('#^https?://[^/\s]+(/\d+\.x)?$#i', $dicebearUrl)) {
                return _t('兜底头像地址格式不正确：填 https://api.dicebear.com（自动跟随官方最新）'
                    . '或 https://api.dicebear.com/11.x（固定使用该版本）');
            }
        }

        return null;
    }

    /**
     * 保存设置
     *
     * 定义了 configHandle 后 Typecho 就不再走默认的写入流程，
     * 因此这里自己把规整后的值写回 options。
     * 这样即使有人绕过表单提交了越界值，落库的也一定是合法配置。
     *
     * @param array $settings
     * @param bool $isInit
     * @throws \Typecho\Plugin\Exception
     */
    public static function configHandle(array $settings, bool $isInit = false): void
    {
        $normalized = self::normalizeSettings($settings);

        \Widget\Plugins\Edit::configPlugin(self::NAME, $normalized);

        // 设置变了（尤其是缓存目录 / 兜底地址），本进程内的缓存全部作废，
        // 并按新目录重新尝试建一次，这样用户改完路径立刻就能看到结果
        self::$settings = $normalized;
        self::$diagnostics = null;
        self::$cleaned = false;
        self::$dicebearState = null;

        self::ensureCacheDir();
        self::writeCacheGuard();
    }

    /**
     * 读取插件的当前设置，永远返回一份完整可用的配置
     *
     * 插件刚启用、或 options 里还没有对应记录时也不能影响前台渲染，
     * 所以这里吞掉异常并回落到默认值。
     *
     * @return array
     */
    public static function settings(): array
    {
        if (null !== self::$settings) {
            return self::$settings;
        }

        $raw = [];

        try {
            $config = \Widget\Options::alloc()->plugin(self::NAME);

            if ($config instanceof \Typecho\Config) {
                $raw = $config->toArray();
            }
        } catch (\Throwable $e) {
            $raw = [];
        }

        return self::$settings = self::normalizeSettings($raw);
    }

    /**
     * 默认设置
     *
     * @return array
     */
    public static function defaultSettings(): array
    {
        return [
            'servers'           => self::DEFAULT_SERVERS,
            'dicebearStyle'     => self::DEFAULT_DICEBEAR_STYLE,
            'dicebearUrl'       => self::DEFAULT_DICEBEAR_URL,
            'dicebearAnimation' => '0',
            'ttl'               => '604800',
            'timeout'           => '3',
            'cacheEnabled'      => '1',
            'autoCleanup'       => '1',
            'cleanupRatio'      => '5',
            'cachePath'         => '',
        ];
    }

    /**
     * 是否开启本地缓存
     *
     * 关闭时插件退化为纯代理：每次都回源头像源，不读也不写缓存文件。
     *
     * @return bool
     */
    public static function cacheEnabled(): bool
    {
        return '1' === self::settings()['cacheEnabled'];
    }

    /**
     * 把设置规整成可以安全使用的形式
     *
     * @param array $settings
     * @return array
     */
    public static function normalizeSettings(array $settings): array
    {
        // 先把用户/旧版本真正存下来的值取出来，再合并默认值：
        // 否则默认值会先把空项填满，后面就没法判断「这一项是旧配置里带的，还是默认值」。
        $rawUrl = trim(str_replace("\0", '', (string) ($settings['dicebearUrl'] ?? '')));

        // 旧版本的「版本下拉框 + 自动跟随开关」，新版合并进地址字段，
        // 这里取出来做一次性迁移，迁移完就不再写回这两个键。
        $legacyVersion = trim((string) ($settings['dicebearVersion'] ?? ''));
        $legacyAuto = '0' === (string) ($settings['dicebearAutoVersion'] ?? '1') ? false : true;

        $settings += self::defaultSettings();

        $ttl = (int) $settings['ttl'];
        $settings['ttl'] = (string) ($ttl >= 60 ? $ttl : 604800);

        $timeout = (int) $settings['timeout'];
        $settings['timeout'] = (string) ($timeout >= 1 ? $timeout : 3);

        // 头像源：支持逗号分隔的多个源，按填写顺序依次尝试。
        // 兼容旧版设置项 server（单源）：新值为空时迁移旧值
        $legacy = trim((string) ($settings['server'] ?? ''));
        $servers = trim((string) ($settings['servers'] ?? ''));

        if ('' === $servers) {
            $servers = $legacy;
        }

        $list = [];

        foreach (self::splitServers($servers) as $item) {
            if (preg_match('#^https?://[^/\s]+$#i', $item)) {
                $list[] = $item;
            }
        }

        // 一个合法的源都没有时回落到默认列表，保证永远有源可用
        $settings['servers'] = empty($list) ? self::DEFAULT_SERVERS : implode(',', $list);
        unset($settings['server']);

        // DiceBear 兜底样式
        $style = trim((string) ($settings['dicebearStyle'] ?? ''));
        $settings['dicebearStyle'] = preg_match('/^[A-Za-z0-9_-]+$/', $style)
            ? $style : self::DEFAULT_DICEBEAR_STYLE;

        // DiceBear 兜底动画：默认关闭；是否真的拼进地址还要看版本（11.x 起才支持）
        $settings['dicebearAnimation'] = '1' === (string) $settings['dicebearAnimation'] ? '1' : '0';

        // DiceBear 兜底地址：一个字段同时表达「自动跟随」与「固定版本」——
        // 不带版本（https://api.dicebear.com）= 自动跟随官方最新，
        // 带版本（https://api.dicebear.com/10.x）= 固定使用该版本。
        $parsed = self::parseDicebearUrl($rawUrl);

        // 旧配置迁移：原来「关自动 + 选了版本」的，把版本拼回地址，保持固定版本的行为；
        // 原来「开自动」的直接用主机名，保持自动跟随。
        if (null === $parsed['version'] && !$legacyAuto && preg_match('/^\d+\.x$/i', $legacyVersion)) {
            $parsed['version'] = strtolower($legacyVersion);
        }

        $settings['dicebearUrl'] = $parsed['host']
            . (null === $parsed['version'] ? '' : '/' . $parsed['version']);

        // 旧版本设置项不再使用，直接丢弃
        unset($settings['dicebearVersion'], $settings['dicebearAutoVersion']);

        $ratio = (int) $settings['cleanupRatio'];
        $settings['cleanupRatio'] = (string) ($ratio >= 0 && $ratio <= 100 ? $ratio : 5);

        // 缓存路径：只接受相对路径或绝对路径，剔除 .. 防止跳出站点根目录
        $cachePath = trim(str_replace('\\', '/', (string) $settings['cachePath']));
        $cachePath = str_replace("\0", '', $cachePath);

        if ('' !== $cachePath && preg_match('#(^|/)\.\.(/|$)#', $cachePath)) {
            $cachePath = '';
        }

        $settings['cachePath'] = $cachePath;

        // 旧版本设置项不再使用（开关由启用/禁用插件实现），直接丢弃
        unset($settings['enable']);

        // 回源失败一律降级为「继续使用过期缓存」，不再提供开关，
        // 旧版本落库的 stale 值直接丢弃
        unset($settings['stale']);

        $settings['autoCleanup'] = '1' === (string) $settings['autoCleanup'] ? '1' : '0';

        // 缓存开关：除 '1' 以外的任何值都按关闭处理
        $settings['cacheEnabled'] = '1' === (string) $settings['cacheEnabled'] ? '1' : '0';

        return $settings;
    }

    /**
     * 是否已在本次请求加载过路由 / 钩子
     */
    private static function registerHooks(): void
    {
        // 前台入口：定义头像地址前缀 + 概率清理
        TypechoPlugin::factory('index.php')->begin = [self::class, 'onBegin'];
        // 后台入口：后台也大量用到头像（评论管理、个人设置）
        TypechoPlugin::factory('admin/common.php')->begin = [self::class, 'onBegin'];
    }

    /**
     * 请求开始时的统一处理
     *
     * 必须在任何头像地址生成之前定义 __TYPECHO_GRAVATAR_PREFIX__，
     * 这样 Common::gravatarUrl() 才会把地址指向本站。
     */
    public static function onBegin(): void
    {
        try {
            self::defineGravatarPrefix();

            // 头像请求本身要尽量快，不在这里扫描缓存目录
            if (!self::isAvatarRequest()) {
                self::maybeCleanup();
            }
        } catch (\Throwable $e) {
            // 任何异常都不应该影响页面本身
        }
    }

    /**
     * 当前请求是否就是头像代理请求
     *
     * 头像请求不应该触发目录扫描，否则一次图片请求会被拖慢。
     *
     * @return bool
     */
    private static function isAvatarRequest(): bool
    {
        $path = \Typecho\Request::getInstance()->getPathInfo();

        return is_string($path) && 0 === strpos($path, rtrim(self::routePrefix(), '/'));
    }

    /**
     * 定义头像地址前缀常量
     *
     * Typecho 的 gravatarUrl() 看到这个常量后会直接把它当作地址前缀，
     * 因此这里必须给出完整地址（含协议和站点路径）。
     */
    public static function defineGravatarPrefix(): void
    {
        if (defined('__TYPECHO_GRAVATAR_PREFIX__')) {
            return;
        }

        $options = \Widget\Options::alloc();

        define('__TYPECHO_GRAVATAR_PREFIX__', rtrim($options->index, '/') . self::routePrefix());
    }

    /**
     * 头像路由的路径前缀
     *
     * @return string
     */
    public static function routePrefix(): string
    {
        return '/gravatar-cache/';
    }

    /**
     * 生成某个邮箱的头像地址
     *
     * 主题里如果不想用内核的 gravatar() 方法，可以直接调用这个函数。
     *
     * @param string|null $mail
     * @param int $size
     * @param string|null $rating
     * @param string|null $default
     * @return string
     */
    public static function avatarUrl(?string $mail, int $size = 64, ?string $rating = null, ?string $default = null): string
    {
        $query = ['s' => self::clampSize($size)];

        if (null !== $rating) {
            $query['r'] = $rating;
        }

        if (null !== $default) {
            $query['d'] = $default;
        }

        return Common::url(
            self::routePrefix() . md5(strtolower(trim((string) $mail))) . '?' . http_build_query($query),
            \Widget\Options::alloc()->index
        );
    }

    /**
     * 限制头像尺寸到 Gravatar 支持的范围
     *
     * @param int $size
     * @return int
     */
    public static function clampSize(int $size): int
    {
        if ($size < 1) {
            return 1;
        }

        return $size > self::MAX_SIZE ? self::MAX_SIZE : $size;
    }

    /**
     * 规整客户端传来的参数
     *
     * 所有参数都来自 URL，必须做类型与范围校验：
     * 尺寸限制在 1~2048，评级只接受四个已知值，默认头像只接受关键字或 http(s) 地址。
     *
     * @param string $hash
     * @param int $size
     * @param mixed $rating
     * @param mixed $default
     * @return array
     */
    public static function normalizeParams(string $hash, int $size, $rating, $default): array
    {
        $hash = strtolower($hash);

        if (!preg_match('/^[0-9a-f]{32}$/', $hash)) {
            $hash = md5('');
        }

        $rating = strtoupper(is_string($rating) ? $rating : '');

        if (!in_array($rating, self::RATINGS, true)) {
            $rating = 'G';
        }

        return [
            'hash'    => $hash,
            'size'    => self::clampSize($size),
            'rating'  => $rating,
            'default' => self::safeDefault(is_string($default) ? $default : ''),
        ];
    }

    /**
     * 校验默认头像参数
     *
     * Gravatar 的 d 参数既支持内置关键字也支持图片地址，
     * 这里只放行这两类，其它值一律退回 mm，避免被拼出奇怪的协议。
     *
     * @param string $default
     * @return string
     */
    public static function safeDefault(string $default): string
    {
        $default = trim($default);

        if ('' === $default) {
            return 'mm';
        }

        $lower = strtolower($default);

        if (in_array($lower, self::DEFAULT_KEYWORDS, true)) {
            return $lower;
        }

        if (preg_match('#^https?://[^\s]+$#i', $default)) {
            return $default;
        }

        return 'mm';
    }

    /**
     * 计算缓存文件路径
     *
     * 回源只带 d=404，返回内容由 邮箱 hash + 头像源 + 兜底源（地址/版本/样式/动画）唯一决定，
     * 因此 key 只由这几项组成：同一个人不管浏览器请求多大尺寸，都命中同一份缓存；
     * 兜底地址、版本、样式或动画开关变更后，原来按旧参数缓存的兜底头像不会再被误用。
     *
     * 注意版本取的是「当前生效版本」而不是设置里选的值：
     * 自动跟随官方版本时，官方升级版本线会让 key 一起轮转，旧兜底头像自动失效。
     *
     * @param array $params
     * @return array{data: string, meta: string, fail: string}
     */
    public static function cachePaths(array $params): array
    {
        $settings = self::settings();
        $key = md5($params['hash'] . '|' . $settings['servers'] . '|' . $settings['dicebearUrl']
            . '|' . self::dicebearVersion() . '|' . $settings['dicebearStyle']
            . '|' . $settings['dicebearAnimation']);

        $dir = self::cacheDir() . '/' . substr($key, 0, 2) . '/' . substr($key, 2, 2);

        return [
            'data' => $dir . '/' . $key . '.img',
            'meta' => $dir . '/' . $key . '.json',
            'fail' => $dir . '/' . $key . '.fail',
        ];
    }

    /**
     * 读取缓存元数据
     *
     * @param array $paths
     * @return array|null
     */
    public static function readCache(array $paths): ?array
    {
        if (!is_file($paths['data']) || !is_file($paths['meta'])) {
            return null;
        }

        $raw = @file_get_contents($paths['meta']);

        if (false === $raw) {
            return null;
        }

        $meta = json_decode($raw, true);

        if (!is_array($meta) || empty($meta['mime'])) {
            return null;
        }

        $expireAt = (int) ($meta['expireAt'] ?? 0);

        return [
            'file'     => $paths['data'],
            'mime'     => (string) $meta['mime'],
            'expire'   => (int) ($meta['expire'] ?? 0),
            'expireAt' => $expireAt,
            'fresh'    => $expireAt > time(),
        ];
    }

    /**
     * 写入缓存
     *
     * 先写临时文件再原子 rename，避免并发请求读到半张图片。
     * 写失败只返回 false，不影响本次图片输出。
     *
     * @param array $paths
     * @param string $body
     * @param string $mime
     * @param int $ttl
     * @return bool
     */
    public static function writeCache(array $paths, string $body, string $mime, int $ttl): bool
    {
        $dir = dirname($paths['data']);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        $now = time();

        $meta = json_encode([
            'mime'     => $mime,
            'expire'   => $ttl,
            'expireAt' => $now + $ttl,
            'bytes'    => strlen($body),
            'created'  => $now,
        ], JSON_UNESCAPED_SLASHES);

        $tmpData = $paths['data'] . '.' . getmypid() . '.tmp';
        $tmpMeta = $paths['meta'] . '.' . getmypid() . '.tmp';

        if (false === @file_put_contents($tmpData, $body)) {
            return false;
        }

        if (false === @file_put_contents($tmpMeta, $meta)) {
            @unlink($tmpData);
            return false;
        }

        if (!@rename($tmpData, $paths['data'])) {
            @unlink($tmpData);
            @unlink($tmpMeta);
            return false;
        }

        if (!@rename($tmpMeta, $paths['meta'])) {
            @unlink($tmpMeta);
            return false;
        }

        // 回源成功后清掉失败标记
        self::clearFailMark($paths);

        return true;
    }

    /**
     * 记录一次回源失败
     *
     * @param array $paths
     */
    public static function markFail(array $paths): void
    {
        @file_put_contents($paths['fail'], (string) time());
    }

    /**
     * 回源失败是否还在冷却期内
     *
     * @param array $paths
     * @return bool
     */
    public static function inFailCooldown(array $paths): bool
    {
        if (!is_file($paths['fail'])) {
            return false;
        }

        $at = (int) @file_get_contents($paths['fail']);

        return $at > 0 && (time() - $at) < self::FAIL_COOLDOWN;
    }

    /**
     * 清除失败标记
     *
     * @param array $paths
     */
    private static function clearFailMark(array $paths): void
    {
        if (is_file($paths['fail'])) {
            @unlink($paths['fail']);
        }
    }

    /**
     * 回源获取头像
     *
     * 按定义头像源的顺序逐个尝试（curl 优先，没有 curl 扩展时退回 stream 封装），
     * 成功一个就停止；全部失败时用 DiceBear 按邮箱生成兜底头像。
     *
     * @param array $params
     * @return array|null 成功返回 ['body' => string, 'mime' => string]
     */
    public static function fetchAvatar(array $params): ?array
    {
        $settings = self::settings();
        $timeout = (int) $settings['timeout'];

        // 回源只带 d=404，不带 s / r：
        // 1. 尺寸由缓存端整图返回，浏览器自行缩放，源上的图不需要按尺寸重复下载
        // 2. d=404 表示「源上没有此邮箱的头像就返回 404」，
        //    404 不是故障，而是跳到下一个源、最后落到 DiceBear 的信号
        foreach (self::splitServers($settings['servers']) as $server) {
            $result = self::fetchUrl(
                rtrim($server, '/') . '/avatar/' . $params['hash'] . '?d=404',
                $timeout
            );

            if (null !== $result['mime']) {
                return $result;
            }
        }

        // 所有头像源都没有（404）或全部不可达：用 DiceBear 按邮箱 hash 生成一张兜底头像。
        // 版本线被官方下线（404 / 410）时自动降级到已知可用版本，避免整站头像一起崩。
        $attempts = 0;

        foreach (self::dicebearVersions(self::dicebearVersion()) as $version) {
            if (++$attempts > self::DICEBEAR_VERSION_ATTEMPTS) {
                break;
            }

            $result = self::fetchUrl(self::dicebearUrl($params, $settings, $version), $timeout);

            if (null !== $result['mime']) {
                return $result;
            }

            // 只有「这个版本线不存在」才值得换下一条；
            // 超时 / 429 / 返回非图片是别的问题，换版本只会白等
            if (!in_array($result['status'], [404, 410], true)) {
                break;
            }
        }

        return null;
    }

    /**
     * 下载单个地址并校验内容确实是图片
     *
     * 返回值一定带 status：调用方需要用它区分「版本线不存在（404）」与「网络故障」。
     *
     * @param string $url
     * @param int $timeout
     * @return array{body: string|null, mime: string|null, status: int}
     */
    private static function fetchUrl(string $url, int $timeout): array
    {
        $response = self::download($url, $timeout, ['Accept: image/*']);
        $mime = null === $response['body'] ? null : self::detectMime($response['body']);

        return [
            // 拿回来的不是图片，通常是被运营商 / 防火墙插了页面：body 一并丢弃
            'body'   => null === $mime ? null : $response['body'],
            'mime'   => $mime,
            'status' => $response['status'],
        ];
    }

    /**
     * 兜底头像要尝试的版本线
     *
     * 当前生效版本优先，其余按内置已知列表由新到旧，最多试 DICEBEAR_VERSION_ATTEMPTS 条。
     *
     * @param string $version
     * @return array
     */
    private static function dicebearVersions(string $version): array
    {
        $list = [$version];

        foreach (self::DICEBEAR_KNOWN_VERSIONS as $known) {
            if (!in_array($known, $list, true)) {
                $list[] = $known;
            }
        }

        return $list;
    }

    /**
     * 解析兜底头像地址
     *
     * 一个字段承载两种语义：
     * - https://api.dicebear.com      → host = 该地址，version = null（自动跟随官方最新）
     * - https://api.dicebear.com/10.x → host = https://api.dicebear.com，version = 10.x（固定）
     *
     * 只接受「主机」或「主机 + /N.x」，其余一律回落到默认主机（与旧版的容错行为一致）。
     *
     * @param string $url
     * @return array{host: string, version: string|null}
     */
    private static function parseDicebearUrl(string $url): array
    {
        $url = rtrim(trim(str_replace("\0", '', $url)), '/');

        if (preg_match('#^(https?://[^/\s]+)(?:/(\d+)\.x)?$#i', $url, $match)) {
            return [
                'host'    => $match[1],
                'version' => isset($match[2]) && '' !== $match[2]
                    ? strtolower($match[2] . '.x')
                    : null,
            ];
        }

        return ['host' => self::DEFAULT_DICEBEAR_URL, 'version' => null];
    }

    /**
     * 地址里写死的版本（没有写就是 null）
     *
     * @return string|null
     */
    public static function dicebearPinnedVersion(): ?string
    {
        return self::parseDicebearUrl((string) self::settings()['dicebearUrl'])['version'];
    }

    /**
     * DiceBear 兜底头像地址
     *
     * 用邮箱 hash 作为 seed，同一个邮箱永远得到同一张兜底头像。
     * 官方接口要求地址里必须带版本号，这里按「地址 + 版本 + 样式」拼出
     * https://api.dicebear.com/11.x/waves/svg?seed=<hash>。
     *
     * @param array $params
     * @param array $settings
     * @param string|null $version 指定版本线（降级重试时用）；为空时用当前生效版本
     * @return string
     */
    public static function dicebearUrl(array $params, array $settings, ?string $version = null): string
    {
        $parsed = self::parseDicebearUrl((string) ($settings['dicebearUrl'] ?? ''));
        $host = $parsed['host'];

        $version = null === $version ? self::dicebearVersion() : $version;

        if (!preg_match('/^\d+\.x$/', $version)) {
            $version = null !== $parsed['version'] ? $parsed['version'] : self::DICEBEAR_LATEST_VERSION;
        }

        $url = $host . '/' . $version . '/' . rawurlencode($settings['dicebearStyle'])
            . '/svg?seed=' . rawurlencode($params['hash']);

        if (self::dicebearAnimationParam($settings, $version)) {
            $url .= '&animation=true';
        }

        return $url;
    }

    /**
     * 这条版本线该不该拼 animation=true
     *
     * DiceBear 从 11.x 起才支持动画参数，10.x 及更低版本会接受但忽略，
     * 所以低版本干脆不拼，避免看起来像开关失效。另外只有 SVG 会动，
     * 插件请求的正是 SVG，格式这一层天然满足。
     *
     * @param array $settings
     * @param string $version
     * @return bool
     */
    private static function dicebearAnimationParam(array $settings, string $version): bool
    {
        return '1' === (string) ($settings['dicebearAnimation'] ?? '0')
            && self::versionMajor($version) >= 11;
    }

    /**
     * 兜底头像动画的当前状态（后台面板展示用）
     *
     * @return array{enabled: bool, version: string, supported: bool}
     */
    public static function dicebearAnimationStatus(): array
    {
        $settings = self::settings();
        $version = self::dicebearVersion();

        return [
            'enabled'   => '1' === (string) $settings['dicebearAnimation'],
            'version'   => $version,
            'supported' => self::versionMajor($version) >= 11,
        ];
    }

    /**
     * 后台面板展示用的示例地址
     *
     * 用固定邮箱的 hash 拼一条真实可点的地址，方便用户一眼确认
     * 「地址 + 版本 + 样式」最终拼成了什么。
     *
     * @return string
     */
    public static function dicebearSampleUrl(): string
    {
        return self::dicebearUrl(['hash' => md5('avatar-proxy-cache@example.com')], self::settings());
    }

    /**
     * 拆分头像源列表
     *
     * @param string $servers 逗号分隔的源列表
     * @return array
     */
    public static function splitServers(string $servers): array
    {
        $list = [];

        foreach (explode(',', $servers) as $item) {
            $item = trim($item);

            if ('' !== $item) {
                $list[] = rtrim($item, '/');
            }
        }

        return $list;
    }

    /**
     * 下载一个地址
     *
     * 统一返回 ['body' => string|null, 'status' => int]：
     * status 为 0 表示连 HTTP 状态都没拿到（DNS / 连接 / TLS 失败），
     * 调用方据此区分「目标不存在」和「网络不可达」。
     *
     * @param string $url
     * @param int $timeout
     * @param array $headers 额外请求头
     * @return array{body: string|null, status: int}
     */
    private static function download(string $url, int $timeout, array $headers = []): array
    {
        return function_exists('curl_init')
            ? self::downloadByCurl($url, $timeout, $headers)
            : self::downloadByStream($url, $timeout, $headers);
    }

    /**
     * curl 下载
     *
     * @param string $url
     * @param int $timeout
     * @param array $headers
     * @return array{body: string|null, status: int}
     */
    private static function downloadByCurl(string $url, int $timeout, array $headers): array
    {
        $ch = curl_init($url);

        if (false === $ch) {
            return ['body' => null, 'status' => 0];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => max(1, min(2, $timeout)),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'TypechoAvatarProxyCache/2.4',
            CURLOPT_HTTPHEADER     => $headers,
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        // PHP 8.0 起 curl_close() 已是空操作，这里不再调用

        if (false === $body || $status < 200 || $status >= 300) {
            return ['body' => null, 'status' => $status];
        }

        return ['body' => $body, 'status' => $status];
    }

    /**
     * 无 curl 扩展时的流封装下载
     *
     * @param string $url
     * @param int $timeout
     * @param array $headers
     * @return array{body: string|null, status: int}
     */
    private static function downloadByStream(string $url, int $timeout, array $headers): array
    {
        $header = '';

        foreach ($headers as $line) {
            $header .= $line . "\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => $timeout,
                'follow_location' => 1,
                'max_redirects'   => 3,
                'header'          => $header,
            ],
            'ssl'  => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);
        $status = 0;

        // 重定向时 $http_response_header 会有多条状态行，取最后一条才是最终结果
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
                    $status = (int) $match[1];
                }
            }
        }

        if (false === $body || $status < 200 || $status >= 300) {
            return ['body' => null, 'status' => $status];
        }

        return ['body' => $body, 'status' => $status];
    }

    /**
     * 当前生效的 DiceBear 版本线
     *
     * 地址里写了版本 → 固定使用该版本；
     * 地址里没写版本 → 用落盘的官方最新探测结果，没有结果就用插件内置最新。
     *
     * 探测结果与地址绑定：换了地址（或从固定改成自动）后旧结果不生效。
     * 前台只读这份缓存，绝不在这里发网络请求，避免一次头像请求被拖慢。
     *
     * @return string
     */
    public static function dicebearVersion(): string
    {
        $parsed = self::parseDicebearUrl((string) self::settings()['dicebearUrl']);

        if (null !== $parsed['version']) {
            return $parsed['version'];
        }

        $state = self::dicebearVersionState();

        if ($state['host'] === $parsed['host'] && '' !== $state['version']) {
            return $state['version'];
        }

        return self::DICEBEAR_LATEST_VERSION;
    }

    /**
     * 读取 DiceBear 版本探测缓存
     *
     * @return array{version: string, checked: int, nextCheck: int, host: string}
     */
    public static function dicebearVersionState(): array
    {
        if (null !== self::$dicebearState) {
            return self::$dicebearState;
        }

        $empty = ['version' => '', 'checked' => 0, 'nextCheck' => 0, 'host' => ''];
        $raw = @file_get_contents(self::dicebearVersionFile());

        if (false === $raw) {
            return self::$dicebearState = $empty;
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || !preg_match('/^\d+\.x$/', (string) ($data['version'] ?? ''))) {
            return self::$dicebearState = $empty;
        }

        return self::$dicebearState = [
            'version'   => (string) $data['version'],
            'checked'   => (int) ($data['checked'] ?? 0),
            'nextCheck' => (int) ($data['nextCheck'] ?? 0),
            'host'      => (string) ($data['host'] ?? ''),
        ];
    }

    /**
     * 后台进入面板时按需探测一次官方版本
     *
     * 只在「地址里没写版本」（自动跟随）且超过探测间隔时执行，
     * 固定版本的地址不探测，避免无意义的后台请求。
     * 任何异常都吞掉，面板打不开比版本号旧一版严重得多。
     */
    public static function maybeCheckDicebearVersion(): void
    {
        try {
            if (null !== self::dicebearPinnedVersion()) {
                return;
            }

            self::checkDicebearVersion(false);
        } catch (\Throwable $e) {
        }
    }

    /**
     * 探测当前兜底地址支持的最新版本线
     *
     * 官方没有「最新版本」接口，但 /{版本}.x/ 会返回该版本线的样式清单（JSON），
     * 所以从内置最新版本往上逐个试，第一个不存在的就是边界。
     * 这样既能追上官方升版（11.x → 12.x），又完全不依赖第三方服务。
     *
     * @param bool $force 忽略探测间隔
     * @return array{version: string, checked: int, nextCheck: int, host: string}
     */
    public static function checkDicebearVersion(bool $force = false): array
    {
        $parsed = self::parseDicebearUrl((string) self::settings()['dicebearUrl']);
        $host = $parsed['host'];

        // 地址里写了版本说明是固定版本，用该版本作为探测起点；没写则从内置最新往上探
        $prefer = null !== $parsed['version'] ? $parsed['version'] : '';

        $state = self::dicebearVersionState();
        $now = time();

        // 换了兜底地址就重新探测：旧地址的探测结果对新地址没有意义
        if ($state['host'] !== $host) {
            $state = ['version' => '', 'checked' => 0, 'nextCheck' => 0, 'host' => $host];
        }

        if (!$force && $state['nextCheck'] > $now) {
            return $state;
        }

        $detected = self::detectDicebearVersion($host, $prefer);

        $state['checked'] = $now;
        $state['nextCheck'] = $now + ('' !== $detected
            ? self::DICEBEAR_VERSION_TTL
            : self::DICEBEAR_VERSION_RETRY);

        if ('' !== $detected) {
            $state['version'] = $detected;
        }

        self::$dicebearState = $state;
        self::writeDicebearVersionState($state);

        return $state;
    }

    /**
     * 探测某个兜底地址上最新的可用版本线
     *
     * @param string $host
     * @param string $prefer 地址里写死的版本（如有），作为探测起点与降级目标
     * @return string 探测失败返回空串（调用方保留上一次结果）
     */
    public static function detectDicebearVersion(string $host, string $prefer = ''): string
    {
        $host = rtrim(trim($host), '/');

        if ('' === $host) {
            return '';
        }

        $timeout = 3;
        $networkFailures = 0;
        $startMajor = max(self::versionMajor($prefer), self::versionMajor(self::DICEBEAR_LATEST_VERSION));
        $found = '';

        for ($major = $startMajor + 1; $major <= $startMajor + self::DICEBEAR_VERSION_LOOKAHEAD; $major++) {
            $probe = self::probeDicebearVersion($host, $major, $timeout);

            if (null === $probe) {
                // 连 HTTP 状态都拿不到，说明整个兜底地址不可达，继续试没有意义
                if (++$networkFailures >= 2) {
                    return '';
                }

                continue;
            }

            $networkFailures = 0;

            if (!$probe) {
                break;
            }

            $found = $major . '.x';
        }

        if ('' !== $found) {
            return $found;
        }

        // 没有更新的版本：确认起点版本本身可用（自部署实例未必支持内置最新版本）。
        // 起点是「地址里写死的版本」与「内置最新」中的较大者。
        $probe = self::probeDicebearVersion($host, $startMajor, $timeout);

        if (true === $probe) {
            return $startMajor . '.x';
        }

        if (null === $probe) {
            return '';
        }

        // 起点版本也不可用（用户填了不存在的版本，或自部署实例只支持旧版本）：
        // 按内置已知列表从新到旧找一条真能用的，找不到就保留原设置。
        foreach (self::DICEBEAR_KNOWN_VERSIONS as $candidate) {
            $major = self::versionMajor($candidate);

            if ($major < 1 || $major === $startMajor) {
                continue;
            }

            // 10.x 之前的版本没有版本清单接口，探测失败不代表不能用，
            // 所以只往下找到 10.x 为止，更低版本交给设置值兜底。
            if ($major < 10) {
                break;
            }

            $probe = self::probeDicebearVersion($host, $major, $timeout);

            if (null === $probe) {
                if (++$networkFailures >= 2) {
                    return '';
                }

                continue;
            }

            $networkFailures = 0;

            if ($probe) {
                return $major . '.x';
            }
        }

        return '';
    }

    /**
     * 探测某条版本线是否存在
     *
     * 10.x 起，版本根路径会返回 {"styles": [...]}；更早的版本没有这个接口，
     * 只能靠设置里的版本号，探测不到就按「未知」处理。
     *
     * @param string $host
     * @param int $major
     * @param int $timeout
     * @return bool|null true = 存在，false = 不存在，null = 网络不通无法判断
     */
    private static function probeDicebearVersion(string $host, int $major, int $timeout): ?bool
    {
        if ($major < 1) {
            return false;
        }

        $response = self::download(
            $host . '/' . $major . '.x/',
            $timeout,
            ['Accept: application/json']
        );

        if (0 === $response['status']) {
            return null;
        }

        if (200 !== $response['status'] || null === $response['body']) {
            return false;
        }

        $data = json_decode($response['body'], true);

        return is_array($data) && !empty($data['styles']) && is_array($data['styles']);
    }

    /**
     * 从 11.x 这样的版本线里取主版本号
     *
     * @param string $version
     * @return int
     */
    private static function versionMajor(string $version): int
    {
        return preg_match('/^(\d+)\.x$/i', trim($version), $match) ? (int) $match[1] : 0;
    }

    /**
     * 版本探测缓存的落盘路径
     *
     * 放在缓存目录根下（与 .fallback.json 同级），不参与两级分片，
     * 也不会被清理逻辑扫到。
     *
     * @return string
     */
    private static function dicebearVersionFile(): string
    {
        return self::cacheDir() . '/.dicebear-version.json';
    }

    /**
     * 写入版本探测缓存
     *
     * 写不进去只是每次都按设置里的版本走，不影响头像输出。
     *
     * @param array $state
     */
    private static function writeDicebearVersionState(array $state): void
    {
        $dir = self::cacheDir();

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }

        @file_put_contents(
            self::dicebearVersionFile(),
            json_encode($state, JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * 用文件头判断 MIME
     *
     * 只认头像源会返回的五种格式（jpeg / png / gif / webp / svg）。
     * 比 getimagesize / finfo 便宜，也不依赖 GD 或 fileinfo 扩展。
     *
     * @param string $body
     * @return string|null
     */
    public static function detectMime(string $body): ?string
    {
        if (strlen($body) < 12) {
            return null;
        }

        // SVG（DiceBear 兜底头像返回的就是这种格式）
        if (preg_match('/^\s*(?:<\?xml[\s\S]*?\?>)?\s*<svg[\s>]/i', substr($body, 0, 512))) {
            return 'image/svg+xml';
        }

        if (0 === strncmp($body, "\xFF\xD8\xFF", 3)) {
            return 'image/jpeg';
        }

        if (0 === strncmp($body, "\x89PNG\r\n\x1a\n", 8)) {
            return 'image/png';
        }

        if (0 === strncmp($body, 'GIF87a', 6) || 0 === strncmp($body, 'GIF89a', 6)) {
            return 'image/gif';
        }

        if (0 === strncmp($body, 'RIFF', 4) && 'WEBP' === substr($body, 8, 4)) {
            return 'image/webp';
        }

        return null;
    }

    /**
     * 空白占位图
     *
     * 回源失败又没有可用缓存时输出，保证 <img> 永远不会裂图。
     * 一张 1x1 透明 PNG，浏览器会按属性里的宽高拉伸。
     *
     * 兜底用的万无一失优先于好看：即使 base64 解码意外失败，
     * 也要返回一段合法的 GIF89a 最小字节，保证 Content-Type 与内容一致。
     *
     * @return array{body: string, mime: string}
     */
    public static function placeholder(): array
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            true
        );

        if (is_string($png) && '' !== $png) {
            return ['body' => $png, 'mime' => 'image/png'];
        }

        // 1x1 透明 GIF，43 字节，任何解码环境下都可用
        return ['body' => "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF!"
            . "\xF9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;",
            'mime' => 'image/gif'];
    }

    /**
     * 记录一次降级
     *
     * 回源失败（所有头像源 + DiceBear 兜底都没拿到图）时写入一份记录，
     * 后台面板据此提示异常。文件放在缓存目录根下，不参与两级分片，
     * 也不影响头像缓存本身。
     *
     * @param string $reason stale = 用了过期旧缓存，placeholder = 返回了空白占位图
     */
    public static function recordFallback(string $reason): void
    {
        $count = 0;
        $raw = @file_get_contents(self::fallbackLogFile());

        if (false !== $raw) {
            $prev = json_decode($raw, true);

            if (is_array($prev) && isset($prev['count'])) {
                $count = (int) $prev['count'];
            }
        }

        @file_put_contents(self::fallbackLogFile(), json_encode([
            'time'   => time(),
            'count'  => $count + 1,
            'reason' => 'placeholder' === $reason ? 'placeholder' : 'stale',
        ], JSON_UNESCAPED_SLASHES));
    }

    /**
     * 最近一次降级记录
     *
     * @return array{time: int, count: int, reason: string}|null
     */
    public static function fallbackInfo(): ?array
    {
        $raw = @file_get_contents(self::fallbackLogFile());

        if (false === $raw) {
            return null;
        }

        $info = json_decode($raw, true);

        if (!is_array($info) || empty($info['time'])) {
            return null;
        }

        return [
            'time'   => (int) $info['time'],
            'count'  => (int) ($info['count'] ?? 1),
            'reason' => 'placeholder' === ($info['reason'] ?? '') ? 'placeholder' : 'stale',
        ];
    }

    /**
     * 清除降级记录
     */
    public static function clearFallback(): void
    {
        $file = self::fallbackLogFile();

        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * 降级记录文件路径
     *
     * @return string
     */
    private static function fallbackLogFile(): string
    {
        return self::cacheDir() . '/.fallback.json';
    }

    /**
     * 按概率触发清理
     *
     * @param bool $force
     */
    public static function maybeCleanup(bool $force = false): void
    {
        if (self::$cleaned) {
            return;
        }

        try {
            $settings = self::settings();

            if (!$force) {
                if ('1' !== $settings['autoCleanup']) {
                    return;
                }

                $ratio = (int) $settings['cleanupRatio'];

                if ($ratio <= 0 || random_int(1, 100) > $ratio) {
                    return;
                }
            }

            self::$cleaned = true;
            self::cleanup();
        } catch (\Throwable $e) {
            // 清理只是维护性动作，失败不能影响页面
        }
    }

    /**
     * 删除过期缓存
     *
     * @param int $limit 单次最多处理的文件数，避免超大目录拖慢请求
     * @return int 删除的文件（含元数据）数量
     */
    public static function cleanup(int $limit = 500): int
    {
        $root = self::cacheDir();

        if (!is_dir($root)) {
            return 0;
        }

        $now = time();
        $deleted = 0;
        $level1 = @scandir($root);

        if (false === $level1) {
            return 0;
        }

        foreach ($level1 as $dir1) {
            if ('.' === $dir1 || '..' === $dir1) {
                continue;
            }

            $path1 = $root . '/' . $dir1;

            if (!is_dir($path1)) {
                continue;
            }

            $level2 = @scandir($path1);

            if (false === $level2) {
                continue;
            }

            foreach ($level2 as $dir2) {
                if ('.' === $dir2 || '..' === $dir2) {
                    continue;
                }

                $path2 = $path1 . '/' . $dir2;

                if (!is_dir($path2)) {
                    continue;
                }

                $files = @scandir($path2);

                if (false === $files) {
                    continue;
                }

                foreach ($files as $file) {
                    if ($deleted >= $limit) {
                        return $deleted;
                    }

                    if ('.' === $file || '..' === $file) {
                        continue;
                    }

                    $full = $path2 . '/' . $file;

                    if (!is_file($full)) {
                        continue;
                    }

                    // 进程异常退出留下的临时文件，超过 1 小时直接丢弃
                    if ('.tmp' === substr($file, -4)) {
                        if (@filemtime($full) < $now - 3600 && @unlink($full)) {
                            $deleted++;
                        }

                        continue;
                    }

                    // 失败标记：只对"从没成功缓存过"的头像有意义，
                    // 一旦超过冷却时间就该回收，否则回源长期失败时会无限堆积
                    if ('.fail' === substr($file, -5)) {
                        $hasMeta = is_file(substr($full, 0, -5) . '.json');

                        if (!$hasMeta && @filemtime($full) < $now - self::FAIL_COOLDOWN && @unlink($full)) {
                            $deleted++;
                        }

                        continue;
                    }

                    if ('.json' !== substr($file, -5)) {
                        continue;
                    }

                    $raw = @file_get_contents($full);
                    $meta = false === $raw ? null : json_decode($raw, true);

                    // 元数据损坏：连图片一起清掉，下次请求会重新回源
                    if (!is_array($meta)) {
                        @unlink($full);
                        @unlink(substr($full, 0, -5) . '.img');
                        $deleted++;
                        continue;
                    }

                    if ((int) ($meta['expireAt'] ?? 0) > $now) {
                        continue;
                    }

                    @unlink(substr($full, 0, -5) . '.img');
                    @unlink(substr($full, 0, -5) . '.fail');
                    @unlink($full);
                    $deleted++;
                }

                // 顺手删掉清空后的目录
                $left = @scandir($path2);

                if (is_array($left) && 2 === count($left)) {
                    @rmdir($path2);
                }
            }
        }

        return $deleted;
    }

    /**
     * 统计缓存占用
     *
     * @return array{files: int, bytes: int, expired: int}
     */
    public static function stats(): array
    {
        $result = ['files' => 0, 'bytes' => 0, 'expired' => 0];
        $root = self::cacheDir();

        if (!is_dir($root)) {
            return $result;
        }

        $now = time();
        $level1 = @scandir($root);

        if (false === $level1) {
            return $result;
        }

        foreach ($level1 as $dir1) {
            if ('.' === $dir1 || '..' === $dir1) {
                continue;
            }

            $path1 = $root . '/' . $dir1;

            if (!is_dir($path1)) {
                continue;
            }

            $level2 = @scandir($path1);

            if (false === $level2) {
                continue;
            }

            foreach ($level2 as $dir2) {
                if ('.' === $dir2 || '..' === $dir2) {
                    continue;
                }

                $path2 = $path1 . '/' . $dir2;

                if (!is_dir($path2)) {
                    continue;
                }

                $files = @scandir($path2);

                if (false === $files) {
                    continue;
                }

                foreach ($files as $file) {
                    if ('.json' !== substr($file, -5)) {
                        continue;
                    }

                    $full = $path2 . '/' . $file;
                    $dataFile = substr($full, 0, -5) . '.img';

                    $result['files']++;

                    if (is_file($dataFile)) {
                        $result['bytes'] += (int) @filesize($dataFile);
                    }

                    $raw = @file_get_contents($full);
                    $meta = false === $raw ? null : json_decode($raw, true);

                    if (!is_array($meta) || (int) ($meta['expireAt'] ?? 0) <= $now) {
                        $result['expired']++;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * 清空全部缓存
     *
     * 保留 .htaccess（缓存目录的访问保护），只清图片与元数据。
     *
     * @return int 删除的文件数
     */
    public static function flush(): int
    {
        $root = self::cacheDir();

        if (!is_dir($root)) {
            return 0;
        }

        $deleted = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
                continue;
            }

            if ('.htaccess' === $item->getFilename()) {
                continue;
            }

            if (@unlink($item->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * 缓存目录的绝对路径
     *
     * 默认在插件目录下的 cache/。如果插件目录不可写
     * （常见于 1Panel / 宝塔这类用 Docker 挂载、属主与 PHP 运行用户不一致的环境），
     * 可以在插件设置里把目录改到站点下任何可写位置，或直接用绝对路径。
     *
     * @return string
     */
    public static function cacheDir(): string
    {
        $custom = trim((string) self::settings()['cachePath']);

        if ('' === $custom) {
            return __TYPECHO_ROOT_DIR__ . __TYPECHO_PLUGIN_DIR__ . '/' . self::NAME . '/' . self::CACHE_DIR;
        }

        // 绝对路径直接用；相对路径按站点根目录解析，方便填写 usr/cache/gravatar 这类目录
        if (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $custom)) {
            return rtrim($custom, '/\\');
        }

        return rtrim(__TYPECHO_ROOT_DIR__, '/\\') . '/' . trim($custom, '/\\');
    }

    /**
     * 尝试建立缓存目录
     *
     * 这里刻意**不抛异常**：目录不可写是部署环境问题，
     * 不该让插件无法启用。写不了缓存时插件退化成纯代理（每次都回源），
     * 功能仍然可用，具体原因由 diagnostics() 在后台面板里提示。
     *
     * @return bool 是否可用
     */
    private static function ensureCacheDir(): bool
    {
        $dir = self::cacheDir();

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        return is_writable($dir);
    }

    /**
     * 缓存目录诊断信息
     *
     * 用户遇到"不可写"时，真正需要知道的是：
     * 路径是什么、当前 PHP 以谁的身份在跑、该 chown 给谁。
     * 这里一次性把这些都算出来，直接在后台面板显示。
     *
     * @return array{
     *     dir: string,
     *     exists: bool,
     *     writable: bool,
     *     owner: string,
     *     phpUser: string,
     *     hint: string
     * }
     */
    public static function diagnostics(): array
    {
        if (null !== self::$diagnostics) {
            return self::$diagnostics;
        }

        $dir = self::cacheDir();
        $exists = is_dir($dir);
        $writable = $exists && is_writable($dir);

        // 当前 PHP 进程的属主名，用于给出准确的 chown 目标。
        // 优先 posix（php-fpm 下最准），拿不到就留空，由提示语兜底。
        $phpUser = '';

        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = @posix_getpwuid(posix_geteuid());

            if (is_array($info) && isset($info['name'])) {
                $phpUser = (string) $info['name'];
            }
        }

        // 目录属主
        $owner = '';

        if ($exists) {
            $uid = @fileowner($dir);

            if (false !== $uid && function_exists('posix_getpwuid')) {
                $info = @posix_getpwuid($uid);

                if (is_array($info) && isset($info['name'])) {
                    $owner = (string) $info['name'];
                }
            }

            if ('' === $owner) {
                $perms = @fileperms($dir);

                if (false !== $perms) {
                    $owner = _t('未知（权限位 %s）', substr(sprintf('%o', $perms), -4));
                } else {
                    $owner = _t('未知');
                }
            }
        }

        $hint = '';

        if (!$exists) {
            $hint = _t('缓存目录不存在且无法自动创建。请确认插件目录可写，'
                . '或手动创建该目录并把属主改为 PHP 运行用户。');
        } elseif (!$writable) {
            $parent = dirname($dir);
            $cmdUser = '' !== $phpUser ? $phpUser : 'www-data';

            $hint = _t(
                '缓存目录存在但当前 PHP 用户不可写（目录属主：%s，PHP 运行用户：%s）。'
                . '请在服务器上执行：chown -R %s:%s "%s"（若无权限，用 root 执行）。',
                '' !== $owner ? $owner : '未知',
                '' !== $phpUser ? $phpUser : '未知',
                $cmdUser,
                $cmdUser,
                $dir
            );

            if (is_writable($parent)) {
                $hint .= ' ' . _t('父目录可写，也可以删除该目录让插件自动重建。');
            }
        }

        return self::$diagnostics = [
            'dir'      => $dir,
            'exists'   => $exists,
            'writable' => $writable,
            'owner'    => $owner,
            'phpUser'  => $phpUser,
            'hint'     => $hint,
        ];
    }

    /**
     * 缓存是否可用（可写就正常缓存，否则退化为纯代理）
     *
     * @return bool
     */
    public static function cacheAvailable(): bool
    {
        return self::diagnostics()['writable'];
    }

    /**
     * 给缓存目录写一个拒绝直接访问的规则
     *
     * 缓存里只有图片，但也没必要让目录被直接列举。
     * Apache 2.4 用 Require，2.2 用 Deny，两段都用 IfModule 包住，
     * 缺少对应模块时不会因为未知指令报 500。nginx 请参考 README。
     */
    private static function writeCacheGuard(): void
    {
        $file = self::cacheDir() . '/.htaccess';

        if (is_file($file)) {
            return;
        }

        $rule = <<<'HTACCESS'
# TypechoAvatarProxyCache：缓存目录禁止直接访问（头像通过 /gravatar-cache/ 路由输出）
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    <IfModule mod_access_compat.c>
        Order allow,deny
        Deny from all
    </IfModule>
</IfModule>
HTACCESS;

        @file_put_contents($file, $rule . PHP_EOL);
    }

    /**
     * 注册头像路由
     *
     * 放在路由表最前面，避免被主题或其它插件的通配路由抢先匹配。
     */
    private static function registerRoute(): void
    {
        self::removeRoute();

        Helper::addRoute(
            self::ROUTE_NAME,
            self::ROUTE_URL,
            '\TypechoPlugin\TypechoAvatarProxyCache\Widget\Avatar',
            'render',
            'index'
        );

        // 空邮箱的兜底地址 /gravatar-cache/ 紧跟其后
        Helper::addRoute(
            self::ROUTE_EMPTY_NAME,
            self::ROUTE_EMPTY_URL,
            '\TypechoPlugin\TypechoAvatarProxyCache\Widget\Avatar',
            'render',
            self::ROUTE_NAME
        );
    }

    /**
     * 移除头像路由
     */
    private static function removeRoute(): void
    {
        $routingTable = Helper::options()->routingTable;

        foreach ([self::ROUTE_NAME, self::ROUTE_EMPTY_NAME] as $name) {
            if (isset($routingTable[$name])) {
                Helper::removeRoute($name);
            }
        }
    }

    /**
     * 后台面板挂载的菜单索引：1 = 控制台
     *
     * 依据官方文档《路由、Action 与后台面板》：
     * 面板优先放进已有菜单（1 控制台、2 撰写、3 管理、4 设置），
     * 只有内容确实需要独立入口时才用 addMenu() 新建顶级菜单。
     *
     * 放在「控制台」是插件面板最常见的做法：
     * 用户启用插件后回到控制台就能直接看到入口，不必去翻别的菜单。
     */
    private const PANEL_MENU_INDEX = 1;

    /**
     * 后台面板文件（相对插件目录）
     */
    private const PANEL_FILE = self::NAME . '/manage.php';

    /**
     * 历史版本用过的面板文件（相对插件目录）
     *
     * 插件改过名：GravatarCache → AvatarCache → TypechoAvatarProxyCache。
     * 旧名字登记的 panelTable 条目不会自己消失，重新启用时要顺手清掉，
     * 否则左栏会留着一条指向已不存在文件的菜单。
     */
    private const LEGACY_PANEL_FILES = [
        'AvatarCache/manage.php',
        'GravatarCache/manage.php',
    ];

    /**
     * 注册后台面板
     *
     * 挂到「控制台」菜单下（索引 1），与官方文档示例
     * Helper::addPanel(3, 'Guestbook/panel.php', ...) 的用法一致，
     * 只是把菜单换成了控制台。
     *
     * 注册前先把本插件在**任意菜单索引**下的历史残留全部清掉：
     * 旧版本曾把面板挂在独立顶级菜单或「设置」下，
     * Helper::removePanel() 只处理传入的那一个索引，清不干净，
     * 结果就是面板残留在旧位置、重新启用后位置也不变。
     */
    private static function registerPanel(): void
    {
        self::purgePanelEntries();

        Helper::addPanel(
            self::PANEL_MENU_INDEX,
            self::PANEL_FILE,
            _t('头像缓存'),
            _t('头像本地缓存'),
            'administrator'
        );
    }

    /**
     * 移除后台面板
     *
     * 同样按「全部索引」清理，而不是只删固定索引 1：
     * 用户可能升级自把面板挂在别的菜单下的旧版本。
     */
    private static function removePanel(): void
    {
        self::purgePanelEntries();
    }

    /**
     * 清理本插件在 panelTable 里的所有登记
     *
     * Helper::removePanel($index, $fileName) 有两个限制，直接用它无法彻底清理：
     * 1. 只遍历 `child[$index]` 这一个菜单，别的菜单下的同名条目不动；
     * 2. 只会 unset `file` 表里第一个匹配项。
     *
     * 而 `file` 表是「哪些文件被登记过」的白名单（extending.php 靠它放行），
     * `child` 表才是菜单里真正显示的那一条。两者必须一起清，
     * 否则会出现「菜单没了但地址还能访问」或「菜单还在但地址 404」。
     *
     * 这里直接操作 panelTable 选项，逐个索引扫一遍，把本插件的条目全删。
     * 同时清理旧版本（用 addMenu 建的）留下的空顶级菜单，避免左栏残留。
     */
    private static function purgePanelEntries(): void
    {
        $panelTable = \Widget\Options::alloc()->panelTable;

        // 选项损坏或被其他插件写坏时可能是 null，统一按空数组处理，
        // 避免后面出现 "Trying to access array offset on null"
        if (!is_array($panelTable)) {
            $panelTable = [];
        }

        $changed = false;

        // 当前名字 + 历史名字，两种登记都要清
        $files = [urlencode(trim(self::PANEL_FILE, '/'))];
        $targets = [];

        foreach (self::LEGACY_PANEL_FILES as $legacy) {
            $files[] = urlencode(trim($legacy, '/'));
        }

        foreach ($files as $file) {
            $targets[] = 'extending.php?panel=' . $file;
        }

        // 1. 从 file 白名单里删掉本插件（可能有多条）
        if (!empty($panelTable['file']) && is_array($panelTable['file'])) {
            $kept = [];

            foreach ($panelTable['file'] as $item) {
                if (in_array($item, $files, true)) {
                    $changed = true;
                    continue;
                }

                $kept[] = $item;
            }

            $panelTable['file'] = array_values(array_unique($kept));
        }

        // 2. 遍历所有菜单索引，删掉指向本插件面板的条目
        if (!empty($panelTable['child']) && is_array($panelTable['child'])) {
            foreach (array_keys($panelTable['child']) as $index) {
                if (!is_array($panelTable['child'][$index])) {
                    continue;
                }

                $children = [];

                foreach ($panelTable['child'][$index] as $item) {
                    if (is_array($item) && isset($item[2]) && in_array($item[2], $targets, true)) {
                        $changed = true;
                        continue;
                    }

                    $children[] = $item;
                }

                $panelTable['child'][$index] = $children;
            }
        }

        // 3. 清掉已经没有子面板的顶级菜单（旧版本 addMenu 留下的空壳）
        if (!empty($panelTable['parent']) && is_array($panelTable['parent'])) {
            foreach ($panelTable['parent'] as $key => $name) {
                $index = (int) $key + 10;

                if (!empty($panelTable['child'][$index])) {
                    continue;
                }

                // 只清理本插件历史上用过的菜单名，不碰其他插件的菜单
                if ($name === 'Gravatar 缓存') {
                    // 注意：这里只能 unset，绝对不能 array_values 重排。
                    // parent 的下标与 child 的索引靠 `下标 + 10` 绑定，
                    // 一旦重排，其他插件面板的菜单就会错位到别人的菜单下。
                    unset($panelTable['parent'][$key], $panelTable['child'][$index]);
                    $changed = true;
                }
            }
        }

        if ($changed) {
            Helper::setOption('panelTable', $panelTable);
        }
    }
}
