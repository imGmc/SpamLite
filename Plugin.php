<?php

/**
 * SpamLite评论过滤器，SmartSpam简化版
 *
 * @package SpamLite
 * @author 陶小桃Blog Gmc
 * @version 0.2.0
 * @link https://www.gmcllp.cn
 */
class SpamLite_Plugin implements Typecho_Plugin_Interface
{
    /** @var int 日志保留上限 */
    private const LOG_MAX_ENTRIES = 200;

    /** @var int 日志中评论正文截断长度 */
    private const TEXT_TRUNCATE_LENGTH = 200;

    /** @var int 配置页日志展示条数 */
    private const LOG_DISPLAY_COUNT = 20;

    /** @var string 中文占比规则默认阈值（百分比） */
    private const DEFAULT_CHINESE_RATIO = '25';

    /** @var int 中文占比规则生效的最小非空白字符数，低于此长度不参与判定 */
    private const RATIO_MIN_LENGTH = 8;

    /** @var int 通用灌水判定：正文去符号后的字符数上限 */
    private const PRAISE_MAX_LENGTH = 25;

    /** @var string 正则黑名单预填词库（针对博彩/色情类常见模式） */
    private const DEFAULT_REGEX_LIST =
        "# 每行一个正则，需带定界符，末尾 i 表示不区分大小写，u 表示支持中文/Unicode\n"
        . "# 以 # 开头的行是注释，不参与匹配\n"
        . "/1[xXхХ][bBбБ][eEе][tTт]|1xbet/i\n"
        . "/(xvideos|pornhub|onlyfans|xxx|casino|jackpot|slots?|bookmaker|букмекер)/iu\n"
        . "/(bonus|promo code|промокод)/i\n";

    /** @var string 通用灌水夸奖预填词库 */
    private const DEFAULT_PRAISE_LIST =
        "非常认可博主\n感谢分享\n感谢博主\n感谢楼主\n支持博主\n支持一下\n博主厉害\n博主加油\n"
        . "大佬厉害\n写得真好\n写得不错\n写的不错\n说得好\n太棒了\n学习了\n受教了\n收藏了\n"
        . "不错不错\n顶一下\n顶一个\n路过支持\n前来支持\n打卡签到\n每日打卡\n好文章\n好文分享\n";

    private const RULES = [
        ['opt' => 'opt_sensitive_words',   'words' => 'words_sensitive',          'field' => 'text',   'checker' => 'checkInWords',       'name' => '敏感词汇',     'message' => '评论内容中包含敏感词汇'],
        ['opt' => 'opt_regex',             'words' => 'words_regex',              'field' => 'any',    'checker' => 'checkRegex',         'name' => '正则黑名单',   'message' => '评论信息命中正则黑名单'],
        ['opt' => 'opt_foreign_script',    'words' => null,                       'field' => 'text',   'checker' => 'checkForeignScript', 'name' => '混淆字符',     'message' => '评论内容包含西里尔/希腊等文字系统'],
        ['opt' => 'opt_chinese_ratio',     'words' => null,                       'field' => 'text',   'checker' => 'checkChineseRatio',  'name' => '中文占比过低', 'message' => '评论内容的中文字符占比过低'],
        ['opt' => 'opt_no_chinese',        'words' => null,                       'field' => 'text',   'checker' => 'no_chinese',         'name' => '非中文评论',   'message' => '评论内容请包含至少一个中文汉字'],
        ['opt' => 'opt_text_url',          'words' => null,                       'field' => 'text',   'checker' => 'checkTextUrl',       'name' => '正文包含链接', 'message' => '评论内容中包含网址链接'],
        ['opt' => 'opt_praise',            'words' => 'words_praise',             'field' => 'text',   'checker' => 'checkPraise',        'name' => '通用灌水夸奖', 'message' => '评论疑似通用灌水夸奖内容'],
        ['opt' => 'opt_sensitive_nickname','words' => 'words_sensitive_nickname', 'field' => 'author', 'checker' => 'checkInWords',       'name' => '敏感昵称',     'message' => '评论者的昵称包含敏感词汇'],
        ['opt' => 'opt_sensitive_url',     'words' => 'words_sensitive_url',      'field' => 'url',    'checker' => 'checkInWords',       'name' => '敏感网址',     'message' => '评论者的网址包含敏感词汇'],
        ['opt' => 'opt_sensitive_email',   'words' => 'words_sensitive_email',    'field' => 'mail',   'checker' => 'checkInWords',       'name' => '敏感邮箱',     'message' => '评论者的邮箱包含敏感词汇'],
    ];

    public static function activate()
    {
        // Typecho 1.2.x 通过 Plugin::__call('comment', ...) 触发，
        // Typecho 1.3.x 通过 Plugin::filter('comment', ...) 触发；
        // 两版的 hook key 都是 Widget_Feedback:comment，注册方式不变。
        Typecho_Plugin::factory('Widget_Feedback')->comment = array('SpamLite_Plugin', 'filter');
        return _t('SpamLite插件启用成功，请配置需要过滤的内容');
    }

    public static function deactivate() {}

    public static function config(Typecho_Widget_Helper_Form $form)
    {
        if (isset($_GET['clear_log'])) {
            self::handleClearLog();
        }

        $saved = self::getSavedConfig();

        // 设置页读取配置失败时，Typecho 稍后一定会再调用 plugin() 并抛异常。
        // 在这里补一份默认配置，避免因为配置行缺失/损坏导致设置页直接 500。
        if ($saved === null && isset($_GET['config'])) {
            self::createDefaultConfig();
            $saved = self::getSavedConfig();
        }

        $logDefault = '1';

        if ($saved !== null) {
            $savedValues = $saved->toArray();
            $knownKeys = self::configKeys();

            // 旧版本可能留下当前表单没有的配置键（例如 __log_enabled）。
            // Typecho 的 Config::config() 会对每个已保存键调用
            // getInput($key)->value()，未知键会得到 null 并直接 500。
            // 这里补隐藏字段兜住未知键：设置页不再崩溃，旧值也原样保留。
            foreach ($savedValues as $key => $value) {
                if (
                    is_string($key)
                    && preg_match('/^[A-Za-z0-9_]+$/', $key)
                    && !in_array($key, $knownKeys, true)
                ) {
                    $form->addInput(new Typecho_Widget_Helper_Form_Element_Hidden($key, null, ''));
                }
            }

            // 兼容旧键到新日志开关：仅当 log_enabled 不存在时使用 __log_enabled
            $logValue = $savedValues['log_enabled'] ?? $savedValues['__log_enabled'] ?? null;
            if (is_scalar($logValue) && (string)$logValue === '0') {
                $logDefault = '0';
            }
        }

        // 日志区域置顶
        self::renderLogSection();

        $opt_sensitive_words = new Typecho_Widget_Helper_Form_Element_Radio('opt_sensitive_words',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "none",
            _t('敏感词汇操作'), "如果评论中包含敏感词汇列表中的词汇，将执行该操作");
        $form->addInput($opt_sensitive_words);

        $words_sensitive = new Typecho_Widget_Helper_Form_Element_Textarea('words_sensitive', NULL, "",
            _t('敏感词汇'), _t('多条词汇请用换行符隔开'));
        $form->addInput($words_sensitive);

        $opt_regex = new Typecho_Widget_Helper_Form_Element_Radio('opt_regex',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "abandon",
            _t('正则黑名单操作'), "评论的正文/昵称/网址/邮箱任一字段命中正则黑名单时，执行该操作");
        $form->addInput($opt_regex);

        $words_regex = new Typecho_Widget_Helper_Form_Element_Textarea('words_regex', NULL, self::DEFAULT_REGEX_LIST,
            _t('正则黑名单'), _t('每行一个正则表达式，需带定界符（如 /xxx/i），以 # 开头的行视为注释；对正文、昵称、网址、邮箱同时生效'));
        $form->addInput($words_regex);

        $opt_no_chinese = new Typecho_Widget_Helper_Form_Element_Radio('opt_no_chinese',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "none",
            _t('非中文评论操作'), "如果评论中不包含中文，则执行该操作");
        $form->addInput($opt_no_chinese);

        $opt_chinese_ratio = new Typecho_Widget_Helper_Form_Element_Radio('opt_chinese_ratio',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "abandon",
            _t('中文占比过低操作'), "如果评论中文字符占比低于阈值，则执行该操作（可拦截在英文垃圾评论中插入少量中文的绕过行为）");
        $form->addInput($opt_chinese_ratio);

        $min_chinese_ratio = new Typecho_Widget_Helper_Form_Element_Text('min_chinese_ratio', NULL, self::DEFAULT_CHINESE_RATIO,
            _t('中文占比阈值(%)'), _t('0-100 的整数，默认 25；少于 8 个非空白字符的短评论不参与此判定'));
        $form->addInput($min_chinese_ratio);

        $opt_foreign_script = new Typecho_Widget_Helper_Form_Element_Radio('opt_foreign_script',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "abandon",
            _t('混淆字符操作'), "如果评论正文包含西里尔/希腊字母（常见于俄语博彩垃圾与字符混淆），则执行该操作");
        $form->addInput($opt_foreign_script);

        $opt_text_url = new Typecho_Widget_Helper_Form_Element_Radio('opt_text_url',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "waiting",
            _t('正文包含链接操作'), "如果评论正文中出现网址（http/https/www 开头），则执行该操作");
        $form->addInput($opt_text_url);

        $opt_praise = new Typecho_Widget_Helper_Form_Element_Radio('opt_praise',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "waiting",
            _t('通用灌水夸奖操作'), "如果评论去掉标点后较短且命中灌水夸奖短语，则执行该操作");
        $form->addInput($opt_praise);

        $words_praise = new Typecho_Widget_Helper_Form_Element_Textarea('words_praise', NULL, self::DEFAULT_PRAISE_LIST,
            _t('通用灌水夸奖词汇'), _t('每行一个短语；仅当评论去标点后不超过 25 个字符且包含其中短语时判定为灌水'));
        $form->addInput($words_praise);

        $opt_sensitive_nickname = new Typecho_Widget_Helper_Form_Element_Radio('opt_sensitive_nickname',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "none",
            _t('敏感昵称操作'), "如果评论者的昵称包含敏感词汇列表中的词汇，将执行该操作");
        $form->addInput($opt_sensitive_nickname);

        $words_sensitive_nickname = new Typecho_Widget_Helper_Form_Element_Textarea('words_sensitive_nickname', NULL, "",
            _t('敏感昵称词汇'), _t('多条词汇请用换行符隔开'));
        $form->addInput($words_sensitive_nickname);

        $opt_sensitive_url = new Typecho_Widget_Helper_Form_Element_Radio('opt_sensitive_url',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "none",
            _t('敏感网址操作'), "如果评论者的网址包含敏感词汇列表中的词汇，将执行该操作");
        $form->addInput($opt_sensitive_url);

        $words_sensitive_url = new Typecho_Widget_Helper_Form_Element_Textarea('words_sensitive_url', NULL, "",
            _t('敏感网址词汇'), _t('多条词汇请用换行符隔开'));
        $form->addInput($words_sensitive_url);

        $opt_sensitive_email = new Typecho_Widget_Helper_Form_Element_Radio('opt_sensitive_email',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "none",
            _t('敏感邮箱操作'), "如果评论者的邮箱包含敏感词汇列表中的词汇，将执行该操作");
        $form->addInput($opt_sensitive_email);

        $words_sensitive_email = new Typecho_Widget_Helper_Form_Element_Textarea('words_sensitive_email', NULL, "",
            _t('敏感邮箱词汇'), _t('多条词汇请用换行符隔开'));
        $form->addInput($words_sensitive_email);

        $opt_log = new Typecho_Widget_Helper_Form_Element_Radio('log_enabled',
            array('1' => '启用', '0' => '关闭'), $logDefault,
            _t('审计日志'), '每条拦截记录将以JSON格式写入日志');
        $form->addInput($opt_log);
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form) {}

    /**
     * 读取插件配置；失败时返回 null，由调用方决定放行或降级。
     *
     * @return mixed
     */
    private static function getSavedConfig()
    {
        static $errorLogged = false;

        try {
            return Typecho_Widget::widget('Widget_Options')->plugin('SpamLite');
        } catch (\Typecho\Exception $e) {
            // 插件激活时配置行本来就还没写入，这种“读取失败”是预期行为，不记错误日志
            if (!$errorLogged && !isset($_GET['activate'])) {
                $errorLogged = true;
                error_log('SpamLite: 无法读取插件配置，已按降级策略处理: ' . $e->getMessage());
            }
            return null;
        }
    }

    /**
     * 当前表单实际会渲染的配置键。
     *
     * @return array
     */
    private static function configKeys(): array
    {
        $keys = ['log_enabled', 'min_chinese_ratio'];
        foreach (self::RULES as $rule) {
            $keys[] = $rule['opt'];
            if ($rule['words'] !== null) {
                $keys[] = $rule['words'];
            }
        }
        return $keys;
    }

    /**
     * 正常安装时由 Typecho 保存的默认配置。
     *
     * @return array
     */
    private static function defaultConfig(): array
    {
        $defaults = [];
        foreach (self::RULES as $rule) {
            $defaults[$rule['opt']] = 'none';
            if ($rule['words'] !== null) {
                $defaults[$rule['words']] = '';
            }
        }
        $defaults['log_enabled'] = '1';
        $defaults['min_chinese_ratio'] = self::DEFAULT_CHINESE_RATIO;
        return $defaults;
    }

    /**
     * 配置行缺失时补默认值；失败只记录日志，不阻断设置页加载。
     */
    private static function createDefaultConfig(): void
    {
        $defaults = self::defaultConfig();

        try {
            \Widget\Plugins\Edit::configPlugin('SpamLite', $defaults);
        } catch (\Throwable $e) {
            // 常见于配置行存在但 value 为空/损坏：configPlugin 的 array_merge 会失败
            error_log('SpamLite: 写入默认配置失败，尝试清理损坏配置: ' . $e->getMessage());

            try {
                $db = \Typecho\Db::get();
                $db->query($db->delete('table.options')->where('name = ?', 'plugin:SpamLite'));
                \Widget\Plugins\Edit::configPlugin('SpamLite', $defaults);
            } catch (\Throwable $e2) {
                error_log('SpamLite: 无法创建默认配置: ' . $e2->getMessage());
            }
        }

        // Options 在请求开始时已把 options 表读入 $row；即使刚写入数据库，
        // 也要同步内存中的 plugin:SpamLite，否则 Typecho 稍后的 plugin() 仍会抛异常。
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $options->__set('plugin:SpamLite', serialize($defaults));
        } catch (\Throwable $e) {
            error_log('SpamLite: 无法同步内存中的默认配置: ' . $e->getMessage());
        }
    }

    /**
     * 评论过滤器。
     *
     * Typecho 1.2.x：Plugin::__call() 传入 ($comment, $content, $last)，
     * 其中 $last 是前一个 comment 过滤器的返回值（没有前置过滤器时为 null）。
     * Typecho 1.3.x：Plugin::filter('comment', ...) 传入 ($comment, $content, $comment)，
     * 第一个参数已经是前面过滤器处理后的值。
     *
     * 这里统一以第一个参数为准；1.2.x 若存在前置过滤结果，则优先采用它，
     * 以保持与其它评论插件的链式兼容。
     *
     * @param array $comment 评论数据
     * @param mixed $content 当前文章对象（两版都会传，保留参数以兼容）
     * @param mixed $previous 前一个过滤器的返回值（仅 1.2.x 有意义）
     * @return array
     */
    public static function filter($comment, $content = null, $previous = null)
    {
        if (is_array($previous)) {
            $comment = $previous;
        }

        // 前置过滤器返回了非数组值时不继续，避免把字符串/对象当评论数组访问
        if (!is_array($comment)) {
            return $comment;
        }

        // 配置缺失/损坏时放行评论，避免插件故障拖垮整站评论
        $filter_set = self::getSavedConfig();
        if ($filter_set === null) {
            return $comment;
        }

        $logEnabled = self::isLogEnabled($filter_set);

        $shouldWait = false;
        $matchedRules = [];

        foreach (self::RULES as $rule) {
            $optValue = $filter_set->{$rule['opt']} ?? 'none';
            if (!is_scalar($optValue)) {
                continue;
            }
            $optValue = (string)$optValue;
            if ($optValue === 'none') {
                continue;
            }

            if ($rule['field'] === 'any') {
                // 正则黑名单等规则同时检查多个字段
                $parts = [];
                foreach (['text', 'author', 'url', 'mail'] as $anyField) {
                    $v = $comment[$anyField] ?? '';
                    $parts[] = is_scalar($v) ? (string)$v : '';
                }
                $fieldValue = implode("\n", $parts);
            } else {
                $fieldValue = $comment[$rule['field']] ?? '';
                // 恶意/畸形请求可能把字段提交成数组，这里跳过而不是抛 TypeError
                if (!is_scalar($fieldValue)) {
                    continue;
                }
                $fieldValue = (string)$fieldValue;
            }
            if ($fieldValue === '') {
                continue;
            }

            $matched = self::checkRule($rule, $fieldValue, $filter_set);
            if ($matched === false) {
                continue;
            }

            if ($optValue === 'abandon') {
                if ($logEnabled) {
                    $matchText = $rule['checker'] === 'no_chinese' ? '' : $matched;
                    self::log(self::buildRecord($comment, $rule['name'], $matchText, 'abandon'));
                }
                throw new Typecho_Widget_Exception($rule['message'] ?? '评论被拦截', 403);
            }

            $matchText = $rule['checker'] === 'no_chinese' ? '' : $matched;
            $matchedRules[] = ['rule' => $rule['name'], 'matched' => $matchText];
            $shouldWait = true;
        }

        if ($logEnabled && !empty($matchedRules)) {
            foreach ($matchedRules as $m) {
                self::log(self::buildRecord($comment, $m['rule'], $m['matched'], 'waiting'));
            }
        }

        if ($shouldWait) {
            $comment['status'] = 'waiting';
        }

        return $comment;
    }

    private static function isLogEnabled($filter_set): bool
    {
        if ($filter_set === null) {
            return false;
        }
        $v = $filter_set->log_enabled ?? $filter_set->__log_enabled ?? null;
        return !is_scalar($v) || (string)$v !== '0';
    }

    private static function buildRecord(array $comment, string $rule, string $matched, string $action): array
    {
        return [
            'ip' => self::safeUtf8($comment['ip'] ?? ''),
            'author' => self::safeUtf8($comment['author'] ?? ''),
            'mail' => self::safeUtf8($comment['mail'] ?? ''),
            'url' => self::safeUtf8($comment['url'] ?? ''),
            'text' => mb_substr(self::safeUtf8($comment['text'] ?? ''), 0, self::TEXT_TRUNCATE_LENGTH, 'UTF-8'),
            'rule' => $rule,
            'matched' => self::safeUtf8($matched),
            'action' => $action,
        ];
    }

    private static function safeUtf8($s): string
    {
        // 非标量（数组/对象）不应进入日志，直接视为空值
        $s = is_scalar($s) ? (string)$s : '';
        if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        return mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }

    private static function checkInWords(?string $needles, string $haystack): string|false
    {
        if ($haystack === '' || $needles === null || $needles === '') {
            return false;
        }
        $needles = explode("\n", $needles);
        foreach ($needles as $needle) {
            $needle = trim($needle);
            if ($needle !== '' && mb_stripos($haystack, $needle) !== false) {
                return $needle;
            }
        }
        return false;
    }

    private static function hasChinese(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        return preg_match('/\p{Han}/u', $text) === 1;
    }

    private static function checkRule(array $rule, string $fieldValue, $filter_set): string|false
    {
        switch ($rule['checker']) {
            case 'checkInWords':
                $needles = $filter_set->{$rule['words']} ?? '';
                if (!is_scalar($needles)) {
                    return false;
                }
                return self::checkInWords((string)$needles, $fieldValue);
            case 'no_chinese':
                return self::hasChinese($fieldValue) ? false : $rule['name'];
            case 'checkChineseRatio':
                return self::checkChineseRatio($fieldValue, $filter_set);
            case 'checkForeignScript':
                return self::checkForeignScript($fieldValue);
            case 'checkTextUrl':
                return self::checkTextUrl($fieldValue);
            case 'checkPraise':
                return self::checkPraise($fieldValue, $filter_set);
            case 'checkRegex':
                return self::checkRegex($fieldValue, $filter_set);
        }
        return false;
    }

    /**
     * 中文字符占比检查：拦截「英文垃圾评论中插入少量中文」的绕过行为。
     * 短评论（非空白字符不足 RATIO_MIN_LENGTH）不参与判定，避免误伤短回复。
     */
    private static function checkChineseRatio(string $text, $filter_set): string|false
    {
        $trimmed = preg_replace('/\s+/u', '', $text);
        if (!is_string($trimmed) || $trimmed === '' || mb_strlen($trimmed) < self::RATIO_MIN_LENGTH) {
            return false;
        }

        $min = $filter_set->min_chinese_ratio ?? self::DEFAULT_CHINESE_RATIO;
        if (!is_numeric($min)) {
            $min = self::DEFAULT_CHINESE_RATIO;
        }
        $min = max(0.0, min(100.0, (float)$min));

        $hanCount = preg_match_all('/\p{Han}/u', $trimmed);
        $total = mb_strlen($trimmed);
        $ratio = ($hanCount / $total) * 100;

        if ($ratio < $min) {
            return sprintf('中文字符占比 %.0f%%（阈值 %.0f%%，共 %d 字符）', $ratio, $min, $total);
        }
        return false;
    }

    /**
     * 混淆字符检查：俄语博彩/色情垃圾常用西里尔字母，混淆类垃圾混入希腊字母。
     * 中文博客上正常评论几乎不会出现这两类字符。
     */
    private static function checkForeignScript(string $text): string|false
    {
        if (preg_match('/[\p{Cyrillic}\p{Greek}]{2,}/u', $text, $m) === 1) {
            return mb_substr($m[0], 0, 40, 'UTF-8');
        }
        return false;
    }

    /**
     * 正文链接检查：正文里直接贴推广链接是典型垃圾特征。
     */
    private static function checkTextUrl(string $text): string|false
    {
        if (preg_match('/(?:https?:\/\/|www\.)[^\s"\'<>]{4,}/i', $text, $m) === 1) {
            return mb_substr($m[0], 0, 60, 'UTF-8');
        }
        return false;
    }

    /**
     * 通用灌水夸奖检查：正文去标点/符号后不超过 PRAISE_MAX_LENGTH
     * 且包含词库中的短语才判定，长评论不会命中。
     */
    private static function checkPraise(string $text, $filter_set): string|false
    {
        $needles = $filter_set->words_praise ?? '';
        if (!is_scalar($needles)) {
            return false;
        }
        $needles = trim((string)$needles);
        if ($needles === '') {
            return false;
        }

        $normalized = self::normalizePraiseText($text);
        if ($normalized === '' || mb_strlen($normalized) > self::PRAISE_MAX_LENGTH) {
            return false;
        }

        foreach (explode("\n", $needles) as $needle) {
            $needle = self::normalizePraiseText($needle);
            if ($needle !== '' && mb_stripos($normalized, $needle) !== false) {
                return $needle;
            }
        }
        return false;
    }

    private static function normalizePraiseText(string $s): string
    {
        return preg_replace('/[\s\p{P}\p{S}]+/u', '', $s) ?? '';
    }

    /**
     * 正则黑名单：每行一个带定界符的正则，命中任一即返回命中的模式。
     * 无效正则跳过并写 error_log，不会中断过滤链。
     */
    private static function checkRegex(string $multiField, $filter_set): string|false
    {
        $needles = $filter_set->words_regex ?? '';
        if (!is_scalar($needles)) {
            return false;
        }
        $needles = (string)$needles;
        if (trim($needles) === '') {
            return false;
        }

        foreach (explode("\n", $needles) as $pattern) {
            $pattern = trim($pattern);
            if ($pattern === '' || $pattern[0] === '#') {
                continue;
            }
            $result = @preg_match($pattern, $multiField);
            if ($result === false) {
                error_log('SpamLite: 正则黑名单中有无效表达式，已跳过: ' . $pattern);
                continue;
            }
            if ($result === 1) {
                return mb_substr($pattern, 0, 60, 'UTF-8');
            }
        }
        return false;
    }

    private static $logProtectionDone = false;
    private static $clearLogDone = false;

    private static function log(array $record)
    {
        $logDir = __DIR__ . '/logs';
        if (!is_dir($logDir)) {
            if (!@mkdir($logDir, 0755, true) && !is_dir($logDir)) {
                error_log('SpamLite: 无法创建日志目录 ' . $logDir);
                return;
            }
        }

        if (!self::$logProtectionDone) {
            self::$logProtectionDone = true;
            $htaccess = $logDir . '/.htaccess';
            if (!file_exists($htaccess)) {
                @file_put_contents($htaccess, "Require all denied\nDeny from all\n", LOCK_EX);
            }
            $indexFile = $logDir . '/index.html';
            if (!file_exists($indexFile)) {
                @file_put_contents($indexFile, '', LOCK_EX);
            }
        }

        $logFile = self::logFilePath();

        $record['time'] = date('Y-m-d H:i:s');
        $newLine = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($newLine === false) {
            error_log('SpamLite: JSON 编码失败: ' . json_last_error_msg());
            return;
        }

        // ★ 'c' 是只写模式，stream_get_contents 读不到历史内容，导致旧记录每次被覆盖。
        //   改为 'c+' 后既可读又可写，文件不存在时创建，存在时不截断。
        $fp = @fopen($logFile, 'c+');
        if (!is_resource($fp)) {
            error_log('SpamLite: 无法打开日志文件 ' . $logFile . '（请检查 logs 目录写权限）');
            return;
        }
        if (!flock($fp, LOCK_EX)) {
            error_log('SpamLite: 无法锁定日志文件 ' . $logFile);
            fclose($fp);
            return;
        }

        rewind($fp);
        $content = stream_get_contents($fp);
        if ($content === false) {
            // 读取失败时不要贸然覆盖，保留原文件内容
            error_log('SpamLite: 读取日志文件失败 ' . $logFile);
            flock($fp, LOCK_UN);
            fclose($fp);
            return;
        }

        $lines = ($content === '') ? [] : array_values(array_filter(
            explode("\n", rtrim($content, "\n")),
            'strlen'
        ));

        $lines[] = $newLine;

        if (count($lines) > self::LOG_MAX_ENTRIES) {
            $lines = array_slice($lines, -self::LOG_MAX_ENTRIES);
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, implode("\n", $lines) . "\n");
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    private static function logFilePath(): string
    {
        return __DIR__ . '/logs/log';
    }

    private static function getLogEntries(int $n): array
    {
        $logFile = self::logFilePath();
        if (!file_exists($logFile)) {
            return [];
        }
        $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $lines = array_slice($lines, -$n);
        $entries = [];
        foreach ($lines as $line) {
            $data = json_decode($line, true);
            if (is_array($data)) {
                $entries[] = $data;
            }
        }
        return $entries;
    }

    private static function clearLogToken(): string
    {
        $key = __FILE__ . Typecho_Widget::widget('Widget_Options')->siteUrl;
        return substr(hash_hmac('sha256', 'clear_log', $key), 0, 16);
    }

    private static function handleClearLog(): void
    {
        $token = $_GET['_spamlite_token'] ?? '';
        // hash_equals() 只接受字符串；数组 token 会抛 TypeError 并 500 设置页
        if (!is_string($token) || !hash_equals(self::clearLogToken(), $token)) {
            return;
        }
        self::doClearLog();
        self::$clearLogDone = true;
    }

    private static function doClearLog(): void
    {
        $logFile = self::logFilePath();
        if (!file_exists($logFile)) {
            return;
        }
        $fp = @fopen($logFile, 'r+b');
        if (!is_resource($fp)) {
            error_log('SpamLite: 无法打开日志文件进行清空');
            return;
        }
        if (!flock($fp, LOCK_EX)) {
            error_log('SpamLite: 清空日志时无法获取文件锁');
            fclose($fp);
            return;
        }
        ftruncate($fp, 0);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    private static function renderLogSection(): void
    {
        $entries = array_reverse(self::getLogEntries(self::LOG_DISPLAY_COUNT));

        $logFile  = self::logFilePath();
        $dir      = dirname($logFile);
        $writable = is_dir($dir) && is_writable($dir)
            && (!file_exists($logFile) || is_writable($logFile));

        $uri    = $_SERVER['REQUEST_URI'] ?? '';
        $path   = explode('?', $uri, 2)[0];
        $plugin = basename(__DIR__);
        $token  = self::clearLogToken();
        $clearUrl = $path . '?config=' . rawurlencode($plugin)
            . '&clear_log=1&_spamlite_token=' . rawurlencode($token);

        $logText = '';
        if (empty($entries)) {
            $logText = self::$clearLogDone ? '日志已清空' : '暂无日志记录';
        } else {
            $lines = [];
            foreach ($entries as $entry) {
                $lines[] = ($entry['time'] ?? '') . ' | ' . ($entry['ip'] ?? '') . ' | '
                    . ($entry['author'] ?? '') . ' | ' . ($entry['rule'] ?? '')
                    . ' [' . ($entry['action'] ?? '') . ']'
                    . (!empty($entry['matched']) ? ' | matched: ' . $entry['matched'] : '');
            }
            $logText = implode("\n", $lines);
        }

        echo '<div style="margin-bottom:20px;">';
        echo '<h3 style="margin:0 0 8px;font-size:14px;">最近 ' . self::LOG_DISPLAY_COUNT . ' 条日志</h3>';
        echo '<textarea readonly rows="15" style="width:100%;box-sizing:border-box;'
            . 'font-family:Consolas,monospace;font-size:12px;line-height:1.6;'
            . 'background:#f9f9f9;border:1px solid #ddd;border-radius:4px;'
            . 'padding:10px;white-space:pre-wrap;word-break:break-all;">'
            . htmlspecialchars($logText) . '</textarea>';
        echo '<div style="margin-top:6px;font-size:12px;color:#666;">'
            . '文件：' . htmlspecialchars($logFile)
            . ' ｜ 目录可写：' . ($writable
                ? '<span style="color:#6c9c41;">是</span>'
                : '<span style="color:#c33;">否</span>')
            . ' ｜ <a href="' . htmlspecialchars($clearUrl) . '" '
            . 'onclick="return confirm(\'确定清空所有日志？\')">清空日志</a>'
            . '</div>';
        echo '</div>';
    }
}