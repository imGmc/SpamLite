<?php

/**
 * SpamLite评论过滤器，SmartSpam简化版
 *
 * @package SpamLite
 * @author 陶小桃Blog Gmc
 * @version 0.1.7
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

    private const RULES = [
        ['opt' => 'opt_sensitive_words',   'words' => 'words_sensitive',          'field' => 'text',   'checker' => 'checkInWords', 'name' => '敏感词汇',   'message' => '评论内容中包含敏感词汇'],
        ['opt' => 'opt_no_chinese',        'words' => null,                        'field' => 'text',   'checker' => 'no_chinese',   'name' => '非中文评论', 'message' => '评论内容请包含至少一个中文汉字'],
        ['opt' => 'opt_sensitive_nickname','words' => 'words_sensitive_nickname', 'field' => 'author', 'checker' => 'checkInWords', 'name' => '敏感昵称',   'message' => '评论者的昵称包含敏感词汇'],
        ['opt' => 'opt_sensitive_url',     'words' => 'words_sensitive_url',      'field' => 'url',    'checker' => 'checkInWords', 'name' => '敏感网址',   'message' => '评论者的网址包含敏感词汇'],
        ['opt' => 'opt_sensitive_email',   'words' => 'words_sensitive_email',    'field' => 'mail',   'checker' => 'checkInWords', 'name' => '敏感邮箱',   'message' => '评论者的邮箱包含敏感词汇'],
    ];

    public static function activate()
    {
        Typecho_Plugin::factory('Widget_Feedback')->comment = array('SpamLite_Plugin', 'filter');
        return _t('SpamLite插件启用成功，请配置需要过滤的内容');
    }

    public static function deactivate() {}

    public static function config(Typecho_Widget_Helper_Form $form)
    {
        if (isset($_GET['clear_log'])) {
            self::handleClearLog();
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

        $opt_no_chinese = new Typecho_Widget_Helper_Form_Element_Radio('opt_no_chinese',
            array("none" => "无动作", "waiting" => "标记为待审核", "abandon" => "评论失败"), "none",
            _t('非中文评论操作'), "如果评论中不包含中文，则执行该操作");
        $form->addInput($opt_no_chinese);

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
            array('1' => '启用', '0' => '关闭'), '1',
            _t('审计日志'), '每条拦截记录将以JSON格式写入日志');
        $form->addInput($opt_log);
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form) {}

    public static function filter($comment, $widget = null)
    {
        $filter_set = Typecho_Widget::widget('Widget_Options')->plugin('SpamLite');
        if ($filter_set === null) {
            return $comment;
        }

        $logEnabled = self::isLogEnabled($filter_set);

        $shouldWait = false;
        $matchedRules = [];

        foreach (self::RULES as $rule) {
            $optValue = $filter_set->{$rule['opt']} ?? 'none';
            if ($optValue === 'none') {
                continue;
            }

            $fieldValue = $comment[$rule['field']] ?? '';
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
        $v = $filter_set->log_enabled ?? null;
        return $v !== '0';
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
        $s = (string)$s;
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
        if ($rule['checker'] === 'checkInWords') {
            return self::checkInWords($filter_set->{$rule['words']} ?? '', $fieldValue);
        }
        if ($rule['checker'] === 'no_chinese') {
            return self::hasChinese($fieldValue) ? false : $rule['name'];
        }
        return false;
    }

    private static $logProtectionDone = false;
    private static $clearLogDone = false;

    private static function log(array $record)
    {
        $logDir = __DIR__ . '/logs';
        if (!is_dir($logDir)) {
            if (!mkdir($logDir, 0755, true) && !is_dir($logDir)) {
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
        $fp = fopen($logFile, 'c+');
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
        $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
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
        if (!hash_equals(self::clearLogToken(), $token)) {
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
        $fp = fopen($logFile, 'r+b');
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