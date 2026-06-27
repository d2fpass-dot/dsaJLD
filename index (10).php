<?php
session_start();

/**
 * Amir GPT - Hybrid Semantic Search (Improved for Persian)
 * - جستجوی ترکیبی با روش کلمه‌ای + شباهت کسینوسی ساده
 * - بهبود تکه‌تکه‌سازی، امتیازدهی، و پشتیبانی از فارسی
 * - کاملاً روی هاست اشتراکی کار می‌کند (نیاز به PHP 7.4+)
 * - حفظ تمام امکانات قبلی + غیرفعال‌سازی فایل در حالت رایگان
 * - اضافه شده: اشتراک‌گذاری چت، جستجوی پیشرفته در چت‌ها، پین کردن پیام‌ها (با منوی راست‌کلیک)، دیباگ کد (فقط خروجی کد)، تم رنگی (در منوی سه‌نقطه)
 * - اضافه شده: دو حالت برای منبع دانش: دلخواه (آپلود کاربر) و پیش‌فرض (فایل‌های از پوشه danesh)
 */

// ========== نمایش چت اشتراک‌گذاری شده (قبل از هر کد دیگر) ==========
if (isset($_GET['share']) && !empty($_GET['share'])) {
    $share_id = $_GET['share'];
    $share_folder = __DIR__ . "/user_data/shares";
    $file = $share_folder . "/" . $share_id . ".json";
    if (!file_exists($file)) die("❌ لینک اشتراک‌گذاری نامعتبر است یا منقضی شده است.");
    $share_data = json_decode(file_get_contents($file), true);
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>چت اشتراک‌گذاری شده - Amir GPT</title>
        <style>
            body { background: #0e1117; color: #fff; font-family: sans-serif; padding: 20px; max-width: 800px; margin: auto; }
            .message { padding: 12px 16px; border-radius: 15px; margin-bottom: 15px; }
            .user { background: #262730; }
            .assistant { background: #1e1e1e; border: 1px solid #333; }
            .chat-name { font-size: 20px; margin-bottom: 20px; border-bottom: 1px solid #444; padding-bottom: 10px; }
            .footer { margin-top: 30px; text-align: center; font-size: 12px; color: #888; }
        </style>
    </head>
    <body>
        <div class="chat-name">📋 <?= htmlspecialchars($share_data['chat_name']) ?></div>
        <?php foreach ($share_data['messages'] as $msg): ?>
            <?php if (!isset($msg['role'])) continue; ?>
            <div class="message <?= htmlspecialchars($msg['role']) ?>">
                <strong><?= $msg['role'] === 'user' ? '👤 کاربر' : '🤖 Amir GPT' ?></strong>
                <div style="margin-top: 6px;"><?= nl2br(htmlspecialchars($msg['content'] ?? '')) ?></div>
            </div>
        <?php endforeach; ?>
        <div class="footer">این چت با استفاده از Amir GPT به اشتراک گذاشته شده است.</div>
    </body>
    </html>
    <?php
    exit;
}

// -------------------- Config --------------------
$DATA_FOLDER = __DIR__ . "/user_data";
$SECRET_KEY_FILE = $DATA_FOLDER . "/secret.key";
$API_BASE_URL = "https://api.gapgpt.app/v1/chat/completions";
$MODELS_API_URL = "https://api.gapgpt.app/v1/models";
$DEFAULT_MODEL = "gpt-4o";

$FREE_API_KEY   = "bV3mKkYXJQnYvrzbQXQczNxgpftQ5i4m";
$FREE_BASE_URL  = "https://api.mistral.ai/v1/chat/completions";
$FREE_MODEL     = "mistral-medium-2505";

// -------------------- Init storage --------------------
if (!file_exists($DATA_FOLDER)) mkdir($DATA_FOLDER, 0755, true);
if (!file_exists($DATA_FOLDER . "/shares")) mkdir($DATA_FOLDER . "/shares", 0755, true);

// پوشه گروه‌ها (چت گروهی)
$GROUPS_FOLDER = $DATA_FOLDER . "/groups";
if (!file_exists($GROUPS_FOLDER)) mkdir($GROUPS_FOLDER, 0755, true);

// ایجاد پوشه danesh اگر وجود نداشته باشد
$DANESH_FOLDER = __DIR__ . "/danesh";
if (!file_exists($DANESH_FOLDER)) mkdir($DANESH_FOLDER, 0755, true);

// -------------------- Encryption helpers --------------------
if (!file_exists($SECRET_KEY_FILE)) {
    file_put_contents($SECRET_KEY_FILE, bin2hex(random_bytes(16)));
}
$encryption_key = file_get_contents($SECRET_KEY_FILE);

function encrypt_v2(string $data, string $key): string {
    $iv = random_bytes(16);
    $enc = openssl_encrypt($data, 'aes-256-cbc', $key, 0, $iv);
    return base64_encode($enc . '::' . $iv);
}

function decrypt_v2(?string $data, string $key): string {
    if (!$data) return "";
    $decoded = base64_decode($data, true);
    if ($decoded === false) return "";
    $parts = explode('::', $decoded, 2);
    if (count($parts) !== 2) return "";
    $plain = openssl_decrypt($parts[0], 'aes-256-cbc', $key, 0, $parts[1]);
    return $plain ?: "";
}

function get_next_chat_name(array $chats): string {
    $i = 1;
    while (isset($chats["Chat " . $i])) $i++;
    return "Chat " . $i;
}

function get_remaining_balance($api_key) {
    if (empty($api_key)) return "نامشخص";
    $url = "https://api.gapgpt.app/v1/dashboard/billing/subscription";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $api_key"]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $response = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($response, true);
    if (!$data || !isset($data['hard_limit_usd'])) return "نامشخص";
    $limit = (float)$data['hard_limit_usd'];
    $used = isset($data['total_used']) ? (float)$data['total_used'] : 0;
    $remaining = $limit - $used;
    if ($limit > 999) return "نامحدود";
    return number_format($remaining, 2) . " $";
}

// ==================== HYBRID SEARCH (IMPROVED) ====================
function stem_persian($word) {
    $suffixes = ['ها', 'ان', 'تر', 'ترین', 'ی'];
    foreach ($suffixes as $suffix) {
        if (mb_substr($word, -mb_strlen($suffix)) == $suffix) {
            return mb_substr($word, 0, -mb_strlen($suffix));
        }
    }
    return $word;
}

function persian_similarity($word1, $word2) {
    $chars1 = preg_split('//u', $word1, -1, PREG_SPLIT_NO_EMPTY);
    $chars2 = preg_split('//u', $word2, -1, PREG_SPLIT_NO_EMPTY);
    $intersection = array_intersect($chars1, $chars2);
    $union = array_unique(array_merge($chars1, $chars2));
    if (count($union) == 0) return 0;
    return count($intersection) / count($union);
}

function extract_keywords_advanced($query) {
    $stop_words = ['و', 'به', 'از', 'با', 'برای', 'که', 'این', 'آن', 'است', 'چیست', 'کجاست', 'چه', 'چگونه', 'توضیح بده', 'توضیح', 'چرا', 'کی', 'کجا', 'را', 'در', 'برای', 'یک', 'دو', 'سه', 'بود', 'است', 'هست', 'باشم', 'باشی', 'باشد', 'بودن', 'دارم', 'داری', 'دارد', 'کنم', 'کنی', 'کند', 'رو', 'ها', 'های'];
    $query = str_replace(['؟', '!', '،', ';', ':', '.', '(', ')', '[', ']', '{', '}'], ' ', $query);
    $words = preg_split('/\s+/u', trim($query));
    $filtered = [];
    foreach ($words as $word) {
        $word = trim(mb_strtolower($word));
        if (mb_strlen($word) > 2 && !in_array($word, $stop_words)) {
            $filtered[] = $word;
        }
    }
    $phrases = [];
    for ($i = 0; $i < count($filtered) - 1; $i++) {
        $phrases[] = $filtered[$i] . ' ' . $filtered[$i+1];
    }
    for ($i = 0; $i < count($filtered) - 2; $i++) {
        $phrases[] = $filtered[$i] . ' ' . $filtered[$i+1] . ' ' . $filtered[$i+2];
    }
    return array_merge($filtered, $phrases);
}

function get_term_frequency_vector($text, $keywords) {
    $vector = [];
    $text_lower = mb_strtolower($text);
    foreach ($keywords as $kw) {
        $vector[] = substr_count($text_lower, $kw);
    }
    return $vector;
}

function cosine_similarity_text($vecA, $vecB) {
    $dot = 0; $normA = 0; $normB = 0;
    for ($i = 0; $i < count($vecA); $i++) {
        $dot += $vecA[$i] * $vecB[$i];
        $normA += $vecA[$i] * $vecA[$i];
        $normB += $vecB[$i] * $vecB[$i];
    }
    if ($normA == 0 || $normB == 0) return 0;
    return $dot / (sqrt($normA) * sqrt($normB));
}

function advanced_semantic_search($knowledge_content, $query, $max_chunk_size = 2000, $max_chunks = 10) {
    if (empty($knowledge_content)) return null;
    $sentences = preg_split('/(?<=[.؟!؟\n])\s+(?=[آ-یA-Za-z0-9])/u', $knowledge_content);
    $chunks = [];
    $current_chunk = "";
    foreach ($sentences as $sentence) {
        $sentence = trim($sentence);
        if (empty($sentence)) continue;
        if (strlen($current_chunk . $sentence) > $max_chunk_size) {
            if (!empty($current_chunk)) $chunks[] = $current_chunk;
            $current_chunk = $sentence;
        } else {
            $current_chunk .= ($current_chunk ? " " : "") . $sentence;
        }
    }
    if (!empty($current_chunk)) $chunks[] = $current_chunk;
    if (empty($chunks)) return null;
    $keywords = extract_keywords_advanced($query);
    if (empty($keywords)) return null;
    $scored_chunks = [];
    foreach ($chunks as $chunk) {
        if (strlen($chunk) < 15) continue;
        $keyword_score = 0;
        $chunk_lower = mb_strtolower($chunk);
        $words_in_chunk = preg_split('/\s+/u', $chunk_lower);
        foreach ($keywords as $keyword) {
            $keyword_stem = stem_persian($keyword);
            $count = substr_count($chunk_lower, $keyword);
            $keyword_score += $count * 20;
            if (mb_strpos($chunk_lower, $keyword) !== false) $keyword_score += 30;
            foreach ($words_in_chunk as $word) {
                if (mb_strlen($word) < 2) continue;
                $word_stem = stem_persian($word);
                if ($keyword_stem == $word_stem) $keyword_score += 25;
                $sim = persian_similarity($keyword, $word);
                if ($sim > 0.5) $keyword_score += 15 * $sim;
                if (mb_strpos($word, $keyword) !== false || mb_strpos($keyword, $word) !== false) $keyword_score += 20;
            }
        }
        $query_vector = get_term_frequency_vector($query, $keywords);
        $chunk_vector = get_term_frequency_vector($chunk, $keywords);
        $vector_score = cosine_similarity_text($query_vector, $chunk_vector);
        $combined_score = (0.7 * $keyword_score) + (0.3 * $vector_score * 100);
        if ($combined_score > 0) {
            $scored_chunks[] = ['score' => $combined_score, 'content' => $chunk];
        }
    }
    if (empty($scored_chunks)) return null;
    usort($scored_chunks, function($a, $b) { return $b['score'] - $a['score']; });
    $top_chunks = array_slice($scored_chunks, 0, $max_chunks);
    $result = "";
    $counter = 1;
    foreach ($top_chunks as $chunk) {
        $result .= "【متن مرتبط {$counter}】\n" . $chunk['content'] . "\n\n";
        $counter++;
    }
    return empty($result) ? null : $result;
}

// ==================== MODEL FUNCTIONS ====================
function get_available_models($api_key, $force_refresh = false) {
    global $DATA_FOLDER, $MODELS_API_URL;
    if (empty($api_key)) return [];
    $cache_file = $DATA_FOLDER . "/models_cache.json";
    $cache_time = 3600;
    if (!$force_refresh && file_exists($cache_file) && (time() - filemtime($cache_file) < $cache_time)) {
        $cached = json_decode(file_get_contents($cache_file), true);
        if ($cached && isset($cached['models']) && !empty($cached['models'])) {
            return $cached['models'];
        }
    }
    $ch = curl_init($MODELS_API_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $api_key"]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode($response ?: "", true);
    $models = [];
    if ($http_code === 200 && isset($data['data']) && is_array($data['data'])) {
        foreach ($data['data'] as $model) {
            if (isset($model['id']) && is_string($model['id'])) {
                $models[] = $model['id'];
            }
        }
        file_put_contents($cache_file, json_encode(['models' => $models, 'timestamp' => time()]));
    }
    if (empty($models)) {
        $models = ["gpt-4o", "gpt-4-turbo", "gpt-4", "gpt-3.5-turbo"];
    }
    return $models;
}

function test_model($api_key, $model) {
    if (empty($api_key) || empty($model)) return false;
    $payload = json_encode([
        "model" => $model,
        "messages" => [["role" => "user", "content" => "سلام، فقط بگو OK"]],
        "max_tokens" => 10
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($GLOBALS['API_BASE_URL']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Content-Type: application/json",
        "Authorization: Bearer $api_key"
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $res = json_decode($response ?: "", true);
    return ($http_code === 200 && isset($res['choices'][0]['message']['content']));
}

// ==================== KNOWLEDGE BASE FUNCTIONS ====================
function extract_text_from_file($file_path, $file_name) {
    $ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
    $text = "";
    try {
        switch($ext) {
            case 'txt': case 'csv': case 'md': case 'json': case 'xml':
                $text = file_get_contents($file_path);
                break;
            case 'pdf':
                $text = "فایل PDF: " . basename($file_name) . "\n";
                if (function_exists('shell_exec') && !ini_get('safe_mode')) {
                    $output = shell_exec("pdftotext '" . $file_path . "' - 2>/dev/null");
                    if ($output) $text = $output;
                    else $text .= "محتوای فایل PDF:\n" . substr(file_get_contents($file_path), 0, 50000);
                } else {
                    $text .= "محتوای فایل PDF:\n" . substr(file_get_contents($file_path), 0, 50000);
                }
                break;
            case 'docx':
                $text = "فایل ورد: " . basename($file_name) . "\n";
                if (class_exists('ZipArchive')) {
                    $zip = new ZipArchive();
                    if ($zip->open($file_path) === true) {
                        $xml = $zip->getFromName('word/document.xml');
                        $zip->close();
                        $text .= strip_tags(str_replace(['</w:p>', '</w:r>', '</w:t>'], "\n", $xml));
                    }
                }
                break;
            default:
                $text = file_get_contents($file_path);
        }
    } catch (Exception $e) {
        $text = "خطا در خواندن فایل: " . $e->getMessage();
    }
    return $text;
}

function save_knowledge_base($uid, $file_name, $file_content) {
    $knowledge_folder = $GLOBALS['DATA_FOLDER'] . "/knowledge_" . $uid;
    if (!file_exists($knowledge_folder)) mkdir($knowledge_folder, 0755, true);
    $index_file = $knowledge_folder . "/index.json";
    $index = [];
    if (file_exists($index_file)) {
        $index = json_decode(file_get_contents($index_file), true);
    }
    $file_id = time() . "_" . rand(1000, 9999) . "_" . preg_replace('/[^a-zA-Z0-9]/', '_', basename($file_name));
    $content_file = $knowledge_folder . "/" . $file_id . ".txt";
    file_put_contents($content_file, $file_content);
    $index[$file_id] = [
        'name' => $file_name,
        'date' => date('Y-m-d H:i:s'),
        'size' => strlen($file_content),
        'lines' => substr_count($file_content, "\n") + 1
    ];
    file_put_contents($index_file, json_encode($index, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return $file_id;
}

function get_knowledge_list($uid) {
    $knowledge_folder = $GLOBALS['DATA_FOLDER'] . "/knowledge_" . $uid;
    $index_file = $knowledge_folder . "/index.json";
    if (!file_exists($index_file)) return [];
    return json_decode(file_get_contents($index_file), true);
}

function delete_knowledge_base($uid, $file_id = null) {
    $knowledge_folder = $GLOBALS['DATA_FOLDER'] . "/knowledge_" . $uid;
    if (!file_exists($knowledge_folder)) return false;
    if ($file_id === null) {
        $files = glob($knowledge_folder . "/*");
        foreach ($files as $file) {
            if (is_file($file)) unlink($file);
        }
        return true;
    }
    $index_file = $knowledge_folder . "/index.json";
    if (!file_exists($index_file)) return false;
    $index = json_decode(file_get_contents($index_file), true);
    if (isset($index[$file_id])) {
        $content_file = $knowledge_folder . "/" . $file_id . ".txt";
        if (file_exists($content_file)) unlink($content_file);
        unset($index[$file_id]);
        file_put_contents($index_file, json_encode($index, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return true;
    }
    return false;
}

// تابع جدید برای دریافت لیست فایل‌های دانش پیش‌فرض از پوشه danesh
function get_default_knowledge_files() {
    $danesh_folder = __DIR__ . "/danesh";
    if (!file_exists($danesh_folder)) return [];
    $files = scandir($danesh_folder);
    $result = [];
    foreach ($files as $file) {
        if ($file === '.' || $file === '..') continue;
        $file_path = $danesh_folder . '/' . $file;
        if (is_file($file_path)) {
            $result[] = $file;
        }
    }
    return $result;
}

// جستجوی دانش از فایل پیش‌فرض (یک فایل مشخص)
function search_default_knowledge($file_name, $query) {
    $file_path = __DIR__ . "/danesh/" . $file_name;
    if (!file_exists($file_path)) return null;
    $content = extract_text_from_file($file_path, $file_name);
    if (empty($content)) return null;
    $relevant = advanced_semantic_search($content, $query, 2000, 10);
    if ($relevant) {
        return [
            'context' => $relevant,
            'has_knowledge' => true,
            'files' => [$file_name],
            'is_smart_filtered' => true
        ];
    }
    return null;
}

// جستجوی دانش از فایل‌های آپلود شده کاربر (همان تابع قبلی)
function search_knowledge_base_smart($uid, $query) {
    $knowledge_folder = $GLOBALS['DATA_FOLDER'] . "/knowledge_" . $uid;
    $index_file = $knowledge_folder . "/index.json";
    if (!file_exists($index_file)) return null;
    $index = json_decode(file_get_contents($index_file), true);
    if (empty($index)) return null;
    $all_content = "";
    $file_names = [];
    foreach ($index as $file_id => $info) {
        $content_file = $knowledge_folder . "/" . $file_id . ".txt";
        if (file_exists($content_file)) {
            $all_content .= "\n\n========== " . $info['name'] . " ==========\n\n";
            $all_content .= file_get_contents($content_file);
            $file_names[] = $info['name'];
        }
    }
    if (empty($all_content)) return null;
    $relevant_content = advanced_semantic_search($all_content, $query, 2000, 10);
    if ($relevant_content) {
        return [
            'context' => $relevant_content,
            'has_knowledge' => true,
            'files' => $file_names,
            'is_smart_filtered' => true
        ];
    }
    return null;
}

// ========== اشتراک‌گذاری چت ==========
function generate_share_link($chat_name, $messages, $uid) {
    $share_folder = $GLOBALS['DATA_FOLDER'] . "/shares";
    if (!file_exists($share_folder)) mkdir($share_folder, 0755, true);
    $share_id = uniqid() . "_" . substr($uid, 0, 8);
    $share_data = [
        'id' => $share_id,
        'chat_name' => $chat_name,
        'messages' => $messages,
        'created' => time(),
        'uid' => $uid
    ];
    file_put_contents($share_folder . "/" . $share_id . ".json", json_encode($share_data, JSON_UNESCAPED_UNICODE));
    return $share_id;
}

// ========== جستجوی پیشرفته در چت‌ها ==========
function search_in_chats($chats, $query) {
    $results = [];
    $query_lower = mb_strtolower(trim($query));
    if (empty($query_lower)) return $results;
    foreach ($chats as $chat_name => $messages) {
        foreach ($messages as $idx => $msg) {
            if (!isset($msg['content'])) continue;
            $content_lower = mb_strtolower($msg['content']);
            if (mb_strpos($content_lower, $query_lower) !== false) {
                $preview = mb_substr($msg['content'], 0, 150) . (mb_strlen($msg['content']) > 150 ? '...' : '');
                $results[] = [
                    'chat' => $chat_name,
                    'role' => $msg['role'] ?? 'unknown',
                    'content' => $msg['content'],
                    'preview' => $preview,
                    'time' => $msg['time'] ?? '',
                    'index' => $idx
                ];
            }
        }
    }
    return $results;
}

// ========== توابع جدید: پین و دیباگ و تم ==========
function save_user_theme($uid, $theme) {
    $settings_path = $GLOBALS['DATA_FOLDER'] . "/settings_$uid.json";
    $settings = [];
    if (file_exists($settings_path)) {
        $settings = json_decode(file_get_contents($settings_path), true);
    }
    $settings['theme'] = $theme;
    file_put_contents($settings_path, json_encode($settings));
}

function load_user_theme($uid) {
    $settings_path = $GLOBALS['DATA_FOLDER'] . "/settings_$uid.json";
    if (file_exists($settings_path)) {
        $settings = json_decode(file_get_contents($settings_path), true);
        return $settings['theme'] ?? 'dark';
    }
    return 'dark';
}

function toggle_pin_message(&$chats, $chat_name, $index) {
    if (!isset($chats[$chat_name]) || !isset($chats[$chat_name][$index])) {
        return false;
    }
    $msg = &$chats[$chat_name][$index];
    if (!isset($msg['pinned'])) $msg['pinned'] = false;
    $msg['pinned'] = !$msg['pinned'];
    return true;
}

function debug_code_with_mistral($code) {
    global $FREE_API_KEY, $FREE_BASE_URL, $FREE_MODEL;
    if (empty($code)) return ['error' => 'کد وارد نشده است.'];
    $prompt = "کد زیر را بررسی کن و فقط کد اصلاح‌شده را به همراه توضیحات مختصر در قالب یک بلاک کد (با زبان مناسب) برگردان. هیچ توضیح اضافی نده.\n\nکد:\n```\n$code\n```";
    $payload = json_encode([
        "model" => $FREE_MODEL,
        "messages" => [
            ["role" => "system", "content" => "تو یک دستیار دیباگ کد هستی. فقط کد اصلاح‌شده را به همراه توضیحات مختصر در قالب یک بلاک کد برگردان."],
            ["role" => "user", "content" => $prompt]
        ],
        "temperature" => 0.3,
        "max_tokens" => 2048
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init($FREE_BASE_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Content-Type: application/json",
        "Authorization: Bearer $FREE_API_KEY"
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http_code !== 200) {
        return ['error' => "خطا در ارتباط با Mistral API (HTTP $http_code)"];
    }
    $data = json_decode($response, true);
    if (isset($data['choices'][0]['message']['content'])) {
        $content = $data['choices'][0]['message']['content'];
        preg_match('/```(?:\w+)?\s*([\s\S]*?)```/', $content, $matches);
        if (isset($matches[1])) {
            return ['output' => trim($matches[1])];
        } else {
            return ['output' => trim($content)];
        }
    }
    return ['error' => 'پاسخ نامعتبر از API دریافت شد.'];
}

// ==================== GROUP CHAT FUNCTIONS (چت گروهی) ====================
// نام کاربری هر کاربر در فایل username_UID.txt ذخیره می‌شود
function get_username($uid) {
    $f = $GLOBALS['DATA_FOLDER'] . "/username_" . $uid . ".txt";
    return file_exists($f) ? trim(file_get_contents($f)) : "";
}

function save_username($uid, $name) {
    $name = trim($name);
    if ($name === "") return false;
    $name = mb_substr($name, 0, 40);
    file_put_contents($GLOBALS['DATA_FOLDER'] . "/username_" . $uid . ".txt", $name);
    return true;
}

function group_file_path($gid) {
    // جلوگیری از پیمایش مسیر
    $gid = preg_replace('/[^a-zA-Z0-9_]/', '', $gid);
    return $GLOBALS['GROUPS_FOLDER'] . "/" . $gid . ".json";
}

function load_group($gid) {
    if (empty($gid)) return null;
    $f = group_file_path($gid);
    if (!file_exists($f)) return null;
    $data = json_decode(file_get_contents($f), true);
    return is_array($data) ? $data : null;
}

function save_group($group) {
    if (empty($group['id'])) return false;
    file_put_contents(group_file_path($group['id']), json_encode($group, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    return true;
}

function group_member_default($username) {
    return [
        'username' => $username,
        'joined' => time(),
        'msg_count' => 0,
        'unlocked' => false,
        'last_ad_shown_count' => 0
    ];
}

function create_group($uid, $username, $name = null) {
    $gid = "group_" . substr(md5(uniqid($uid, true)), 0, 16);
    if (empty($name)) $name = "گروه " . date('m/d H:i');
    $group = [
        'id' => $gid,
        'name' => mb_substr(trim($name), 0, 60),
        'created' => time(),
        'creator_uid' => $uid,
        'members' => [$uid => group_member_default($username)],
        'messages' => []
    ];
    save_group($group);
    return $gid;
}

function join_group($gid, $uid, $username) {
    $group = load_group($gid);
    if (!$group) return false;
    if (!isset($group['members'][$uid])) {
        $group['members'][$uid] = group_member_default($username);
        save_group($group);
    } elseif ($username && $group['members'][$uid]['username'] !== $username) {
        $group['members'][$uid]['username'] = $username;
        save_group($group);
    }
    return true;
}

function leave_group($gid, $uid) {
    $group = load_group($gid);
    if (!$group) return false;
    if (isset($group['members'][$uid])) {
        unset($group['members'][$uid]);
        if (empty($group['members'])) {
            // اگر هیچ عضوی باقی نماند، فایل گروه حذف می‌شود
            @unlink(group_file_path($gid));
        } else {
            save_group($group);
        }
    }
    return true;
}

// لیست گروه‌هایی که کاربر عضو آن‌هاست
function get_user_groups($uid) {
    $result = [];
    $files = glob($GLOBALS['GROUPS_FOLDER'] . "/*.json");
    if (!$files) return $result;
    foreach ($files as $f) {
        $g = json_decode(file_get_contents($f), true);
        if (is_array($g) && isset($g['id'], $g['members'][$uid])) {
            $result[$g['id']] = [
                'name' => $g['name'] ?? $g['id'],
                'members' => count($g['members'])
            ];
        }
    }
    return $result;
}

// دریافت دانش شخصی هر کاربر (همان منطق چت فردی، بر اساس UID فرستنده)
function retrieve_knowledge_context($uid, $message, $knowledge_mode, $default_knowledge_file) {
    if ($knowledge_mode === 'custom') {
        $list = get_knowledge_list($uid);
        if (!empty($list)) return search_knowledge_base_smart($uid, $message);
    } else {
        if (!empty($default_knowledge_file)) {
            $p = __DIR__ . "/danesh/" . $default_knowledge_file;
            if (file_exists($p)) return search_default_knowledge($default_knowledge_file, $message);
        }
    }
    return null;
}

// ساخت پیام نهایی همراه با متن دانش (همان قالب چت فردی)
function build_final_message($message, $knowledge_context, $use_knowledge_only) {
    if (!$knowledge_context || empty($knowledge_context['context'])) return $message;
    $source_files = $knowledge_context['files'] ?? ['دانش'];
    $source_files_str = implode('، ', $source_files);
    if ($use_knowledge_only) {
        return "【سیستم】فقط بر اساس متن‌های زیر پاسخ بده. اگر پاسخ در این متن‌ها نبود، بگو 'اطلاعاتی در منبع دانش موجود نیست' و جواب نده.

📚 **متن‌های مرتبط از منبع دانش** (از فایل‌های: {$source_files_str}):
================
" . $knowledge_context['context'] . "
================

❓ **سوال کاربر**: {$message}

⚠️ مهم: فقط و فقط بر اساس متن‌های بالا پاسخ بده. حتی اگر خودت می‌دونی، از دانش شخصی استفاده نکن.";
    }
    return "【سیستم】ابتدا بر اساس متن‌های زیر پاسخ بده. اگر اطلاعات کافی نبود، می‌توانی از دانش عمومی خودت هم استفاده کنی.

📚 **متن‌های مرتبط از منبع دانش** (از فایل‌های: {$source_files_str}):
================
" . $knowledge_context['context'] . "
================

❓ **سوال کاربر**: {$message}

لطفاً پاسخ بده. اگر پاسخ در منبع دانش بود، بگو از کدام فایل پیدا شده است.";
}

// ==================== USER IDENTITY ====================
$uid = $_COOKIE['user_id'] ?? bin2hex(random_bytes(10));
setcookie('user_id', $uid, time() + (86400 * 365), "/");

$history_path = "$DATA_FOLDER/h_$uid.json";
$api_path = "$DATA_FOLDER/a_$uid.bin";
$model_preference_file = "$DATA_FOLDER/model_$uid.json";
$settings_path = "$DATA_FOLDER/settings_$uid.json";

$user_mode = "pro";
$theme = 'dark';
$knowledge_mode = 'custom';          // 'custom' یا 'default'
$default_knowledge_file = '';
$knowledge_only = true;              // وضعیت تیک "فقط از دانش" (پیش‌فرض روشن)

if (file_exists($settings_path)) {
    $settings = json_decode(file_get_contents($settings_path), true);
    $user_mode = $settings['mode'] ?? "pro";
    $theme = $settings['theme'] ?? 'dark';
    $knowledge_mode = $settings['knowledge_mode'] ?? 'custom';
    $default_knowledge_file = $settings['default_knowledge_file'] ?? '';
    $knowledge_only = $settings['knowledge_only'] ?? true; // پیش‌فرض true
}

$chats = ["Chat 1" => []];
if (file_exists($history_path)) {
    $loaded = json_decode(file_get_contents($history_path), true);
    if (is_array($loaded) && !empty($loaded)) $chats = $loaded;
}

foreach ($chats as $chat_name => &$chat_data) {
    if (!isset($chat_data['user_msg_count'])) $chat_data['user_msg_count'] = 0;
    if (!isset($chat_data['unlocked'])) $chat_data['unlocked'] = false;
    if (!isset($chat_data['last_ad_shown_count'])) $chat_data['last_ad_shown_count'] = 0;
    foreach ($chat_data as $idx => &$msg) {
        if (is_array($msg) && isset($msg['role'])) {
            if (!isset($msg['pinned'])) $msg['pinned'] = false;
        }
    }
    unset($msg);
}
unset($chat_data);

$current_chat = $_SESSION['chat_id'] ?? array_key_first($chats);
if (!isset($chats[$current_chat])) {
    $current_chat = array_key_first($chats);
    $_SESSION['chat_id'] = $current_chat;
}

$api_key = file_exists($api_path) ? decrypt_v2(file_get_contents($api_path), $encryption_key) : "";

$saved_model = $DEFAULT_MODEL;
if (file_exists($model_preference_file)) {
    $pref = json_decode(file_get_contents($model_preference_file), true);
    if (isset($pref['model'])) $saved_model = $pref['model'];
}

$remaining_messages = "نامشخص";
if (!empty($api_key)) {
    $remaining_messages = get_remaining_balance($api_key);
}

// ==================== GROUP STATE (وضعیت چت گروهی) ====================
$current_username = get_username($uid);
$user_groups = get_user_groups($uid);

// ---- مدیریت لینک دعوت: ?join=GROUP_ID ----
$pending_join = null;
if (isset($_GET['join']) && !empty($_GET['join'])) {
    $join_gid = preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['join']);
    $join_group = load_group($join_gid);
    if (!$join_group) {
        die("❌ لینک دعوت نامعتبر است یا گروه حذف شده است.");
    }
    if (!empty($current_username)) {
        // نام کاربری دارد → مستقیماً به گروه اضافه می‌شود
        join_group($join_gid, $uid, $current_username);
        $_SESSION['active_group'] = $join_gid;
        header("Location: " . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    } else {
        // نام کاربری ندارد → باید ابتدا مودال نام نمایش داده شود
        $pending_join = $join_gid;
    }
}

// گروه فعال فعلی
$active_group_id = $_SESSION['active_group'] ?? null;
$active_group = $active_group_id ? load_group($active_group_id) : null;
if (!$active_group || !isset($active_group['members'][$uid])) {
    $active_group = null;
    $active_group_id = null;
    unset($_SESSION['active_group']);
}
$in_group = ($active_group !== null);

// ==================== AJAX HANDLERS ====================
// باز کردن قفل گروه برای کاربر فعلی (حالت رایگان - کلیک روی تبلیغ)
if (isset($_GET['action']) && $_GET['action'] === 'group_unlock') {
    $gid = $_GET['group'] ?? '';
    $g = load_group($gid);
    if ($g && isset($g['members'][$uid])) {
        $g['members'][$uid]['unlocked'] = true;
        save_group($g);
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false]);
    }
    exit;
}

// پین/لغو پین پیام در گروه
if (isset($_GET['action']) && $_GET['action'] === 'group_toggle_pin') {
    $gid = $_GET['group'] ?? '';
    $index = isset($_GET['index']) ? (int)$_GET['index'] : -1;
    $g = load_group($gid);
    if ($g && isset($g['members'][$uid]) && $index >= 0 && isset($g['messages'][$index])) {
        $g['messages'][$index]['pinned'] = empty($g['messages'][$index]['pinned']);
        save_group($g);
        echo json_encode(['success' => true, 'pinned' => $g['messages'][$index]['pinned']]);
    } else {
        echo json_encode(['success' => false, 'error' => 'پیام یافت نشد']);
    }
    exit;
}

// نظرسنجی پیام‌های گروه برای رفرش خودکار سایر کاربران
if (isset($_GET['action']) && $_GET['action'] === 'group_poll') {
    $gid = $_GET['group'] ?? '';
    $g = load_group($gid);
    if ($g && isset($g['members'][$uid])) {
        echo json_encode(['success' => true, 'count' => count($g['messages'])]);
    } else {
        echo json_encode(['success' => false, 'count' => 0]);
    }
    exit;
}

// ==================== AJAX HANDLERS ====================
if (isset($_GET['action']) && $_GET['action'] === 'get_models') {
    $api_key_local = file_exists($api_path) ? decrypt_v2(file_get_contents($api_path), $encryption_key) : "";
    if (empty($api_key_local)) {
        echo json_encode(['error' => 'no_api_key', 'models' => []]);
        exit;
    }
    $models = get_available_models($api_key_local, isset($_GET['refresh']));
    if (empty($models)) $models = ["gpt-4o", "gpt-4-turbo", "gpt-4", "gpt-3.5-turbo"];
    echo json_encode(['models' => $models]);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'test_model') {
    $api_key_local = file_exists($api_path) ? decrypt_v2(file_get_contents($api_path), $encryption_key) : "";
    $model = trim($_GET['model'] ?? '');
    if (empty($api_key_local)) {
        echo json_encode(['available' => false, 'error' => 'no_api_key']);
        exit;
    }
    $available = false;
    if (!empty($model)) $available = test_model($api_key_local, $model);
    echo json_encode(['available' => $available]);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'get_balance') {
    $api_key = file_exists($api_path) ? decrypt_v2(file_get_contents($api_path), $encryption_key) : "";
    echo json_encode(['balance' => get_remaining_balance($api_key)]);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'get_knowledge_status') {
    $knowledge_list = get_knowledge_list($uid);
    echo json_encode([
        'has_knowledge' => !empty($knowledge_list),
        'files' => $knowledge_list,
        'count' => count($knowledge_list)
    ]);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'unlock_chat') {
    $chat_name = $_GET['chat'] ?? '';
    if ($chat_name && isset($chats[$chat_name])) {
        $chats[$chat_name]['unlocked'] = true;
        file_put_contents($history_path, json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false]);
    }
    exit;
}

// ========== اکشن‌های جدید ==========
if (isset($_GET['action']) && $_GET['action'] === 'share_chat') {
    $chat_name = $_GET['chat'] ?? '';
    if ($chat_name && isset($chats[$chat_name])) {
        $share_id = generate_share_link($chat_name, $chats[$chat_name], $uid);
        $share_url = (isset($_SERVER['HTTPS']) ? "https://" : "http://") . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'] . "?share=" . urlencode($share_id);
        echo json_encode(['success' => true, 'url' => $share_url]);
    } else {
        echo json_encode(['success' => false, 'error' => 'چت وجود ندارد']);
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'search_chats') {
    $query = trim($_GET['q'] ?? '');
    if (mb_strlen($query) < 2) {
        echo json_encode(['results' => []]);
        exit;
    }
    $results = search_in_chats($chats, $query);
    echo json_encode(['results' => $results]);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'toggle_pin') {
    $chat = $_GET['chat'] ?? '';
    $index = isset($_GET['index']) ? (int)$_GET['index'] : -1;
    if ($chat && $index >= 0 && isset($chats[$chat])) {
        if (toggle_pin_message($chats, $chat, $index)) {
            file_put_contents($history_path, json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            echo json_encode(['success' => true, 'pinned' => $chats[$chat][$index]['pinned'] ?? false]);
        } else {
            echo json_encode(['success' => false, 'error' => 'پیام یافت نشد']);
        }
    } else {
        echo json_encode(['success' => false, 'error' => 'پارامتر نامعتبر']);
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'debug_code') {
    $code = $_POST['code'] ?? '';
    $result = debug_code_with_mistral($code);
    echo json_encode($result);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'save_theme') {
    $theme = $_POST['theme'] ?? 'dark';
    $valid_themes = ['dark', 'light', 'blue', 'green', 'purple', 'red'];
    if (in_array($theme, $valid_themes)) {
        save_user_theme($uid, $theme);
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'تم نامعتبر']);
    }
    exit;
}

// ==================== MAIN POST ACTIONS ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ========== تغییر حالت دانش ==========
    if (isset($_POST['knowledge_mode'])) {
        $new_mode = $_POST['knowledge_mode'];
        if (in_array($new_mode, ['custom', 'default'])) {
            $settings = [];
            if (file_exists($settings_path)) {
                $settings = json_decode(file_get_contents($settings_path), true);
            }
            $settings['knowledge_mode'] = $new_mode;
            // اگر به حالت پیش‌فرض رفتیم، تیک "فقط دانش" را خاموش می‌کنیم
            if ($new_mode === 'default') {
                $settings['knowledge_only'] = false;
            }
            // اگر به حالت دلخواه برگشتیم، چیزی تغییر نمی‌دهیم (وضعیت قبلی حفظ می‌شود)
            file_put_contents($settings_path, json_encode($settings));
            // به‌روزرسانی متغیرها برای این صفحه
            $knowledge_mode = $new_mode;
            if ($new_mode === 'default') {
                $knowledge_only = false;
            }
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }
    }

    // ========== انتخاب فایل دانش پیش‌فرض ==========
    if (isset($_POST['select_default_knowledge'])) {
        $file = trim($_POST['select_default_knowledge']);
        // بررسی وجود فایل در پوشه danesh
        $danesh_files = get_default_knowledge_files();
        if (in_array($file, $danesh_files)) {
            $settings = [];
            if (file_exists($settings_path)) {
                $settings = json_decode(file_get_contents($settings_path), true);
            }
            $settings['default_knowledge_file'] = $file;
            // همچنین اطمینان از اینکه حالت پیش‌فرض فعال باشد
            $settings['knowledge_mode'] = 'default';
            // تیک "فقط دانش" را خاموش می‌کنیم (می‌توان کاربر بعداً روشن کند)
            $settings['knowledge_only'] = false;
            file_put_contents($settings_path, json_encode($settings));
            // به‌روزرسانی متغیرها
            $default_knowledge_file = $file;
            $knowledge_mode = 'default';
            $knowledge_only = false;
        }
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== تغییر حالت پرو/رایگان ==========
    if (isset($_POST['switch_mode'])) {
        $new_mode = $_POST['switch_mode'];
        $settings = [];
        if (file_exists($settings_path)) {
            $settings = json_decode(file_get_contents($settings_path), true);
        }
        $settings['mode'] = $new_mode;
        file_put_contents($settings_path, json_encode($settings));
        $user_mode = $new_mode;
        if ($new_mode === 'free' && file_exists($api_path)) unlink($api_path);
        if ($new_mode === 'free' && file_exists($model_preference_file)) unlink($model_preference_file);
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    if (isset($_POST['save_api'])) {
        $new_api = trim($_POST['api_key'] ?? '');
        file_put_contents($api_path, encrypt_v2($new_api, $encryption_key));
        $cache_file = $DATA_FOLDER . "/models_cache.json";
        if (file_exists($cache_file)) unlink($cache_file);
        $_SESSION['chat_id'] = $current_chat;
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== چت گروهی: ذخیره نام کاربری (مودال) ==========
    if (isset($_POST['set_username'])) {
        $uname = trim($_POST['username'] ?? '');
        if ($uname !== '') {
            save_username($uid, $uname);
            $current_username = get_username($uid);
            $pending_action = $_POST['pending_action'] ?? '';
            if ($pending_action === 'create_group') {
                $gid = create_group($uid, $current_username, trim($_POST['group_name'] ?? ''));
                $_SESSION['active_group'] = $gid;
            } elseif ($pending_action === 'join_group') {
                $gid = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['group_id'] ?? '');
                if (load_group($gid)) {
                    join_group($gid, $uid, $current_username);
                    $_SESSION['active_group'] = $gid;
                }
            }
        }
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== چت گروهی: ساخت گروه جدید ==========
    if (isset($_POST['create_group'])) {
        $uname = $current_username ?: trim($_POST['username'] ?? '');
        if ($uname !== '') {
            $gid = create_group($uid, $uname, trim($_POST['group_name'] ?? ''));
            $_SESSION['active_group'] = $gid;
        }
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== چت گروهی: انتخاب گروه (گروه باز می‌شود و چت فردی بسته) ==========
    if (isset($_POST['sel_group'])) {
        $gid = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['sel_group']);
        $g = load_group($gid);
        if ($g && isset($g['members'][$uid])) {
            $_SESSION['active_group'] = $gid;
        }
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== چت گروهی: خروج/حذف گروه ==========
    if (isset($_POST['del_group'])) {
        $gid = preg_replace('/[^a-zA-Z0-9_]/', '', $_POST['del_group']);
        leave_group($gid, $uid);
        if (($_SESSION['active_group'] ?? '') === $gid) unset($_SESSION['active_group']);
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    if (isset($_POST['new_chat'])) {
        $n = get_next_chat_name($chats);
        $chats[$n] = ['user_msg_count' => 0, 'unlocked' => false, 'last_ad_shown_count' => 0];
        $current_chat = $n;
        unset($_SESSION['active_group']); // بستن گروه هنگام رفتن به چت فردی
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
    }

    if (isset($_POST['sel_chat'])) {
        $selected = $_POST['sel_chat'];
        if (isset($chats[$selected])) $current_chat = $selected;
        unset($_SESSION['active_group']); // بستن گروه هنگام انتخاب چت فردی
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
    }

    if (isset($_POST['del_chat']) && count($chats) > 1) {
        $to_delete = $_POST['del_chat'];
        if (isset($chats[$to_delete])) {
            unset($chats[$to_delete]);
            if ($current_chat === $to_delete || !isset($chats[$current_chat])) {
                $current_chat = array_key_first($chats);
            }
        }
        unset($_SESSION['lock_error']);
        unset($_SESSION['show_ad_modal']);
    }

    if (isset($_POST['save_model_preference'])) {
        $selected_model = trim($_POST['selected_model'] ?? $DEFAULT_MODEL);
        file_put_contents($model_preference_file, json_encode(['model' => $selected_model]));
        $_SESSION['selected_model'] = $selected_model;
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    if (isset($_FILES['knowledge_file']) && isset($_POST['upload_knowledge'])) {
        if (!empty($_FILES['knowledge_file']['tmp_name'])) {
            $file_name = $_FILES['knowledge_file']['name'];
            $tmp_path = $_FILES['knowledge_file']['tmp_name'];
            $extracted_text = extract_text_from_file($tmp_path, $file_name);
            save_knowledge_base($uid, $file_name, $extracted_text);
        }
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    if (isset($_POST['delete_knowledge'])) {
        $file_id = $_POST['delete_knowledge'];
        delete_knowledge_base($uid, $file_id);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== ارسال پیام در گروه (چت گروهی) ==========
    if (isset($_POST['msg']) && trim($_POST['msg']) !== "" && isset($_POST['is_group']) && $_POST['is_group'] === '1') {
        $gid = $_SESSION['active_group'] ?? '';
        $group = load_group($gid);
        if (!$group || !isset($group['members'][$uid])) {
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        $message = trim($_POST['msg']);
        $username = get_username($uid) ?: 'کاربر';
        $member = &$group['members'][$uid];
        if (!isset($member['msg_count'])) $member['msg_count'] = 0;
        if (!isset($member['unlocked'])) $member['unlocked'] = false;
        if (!isset($member['last_ad_shown_count'])) $member['last_ad_shown_count'] = 0;

        // تشخیص منشن دستیار: فقط اگر پیام شامل @amirgpt باشد، هوش مصنوعی پاسخ می‌دهد؛ در غیر این صورت کاربران با هم چت می‌کنند
        $is_ai_mention = (bool)preg_match('/@amirgpt/iu', $message);
        $query = $is_ai_mention ? trim(preg_replace('/@amirgpt/iu', '', $message)) : $message;
        if ($query === '') $query = $message;

        // قفل حالت رایگان (هر کاربر جداگانه) - فقط برای درخواست از هوش مصنوعی
        if ($is_ai_mention && $user_mode === 'free' && !$member['unlocked']) {
            $_SESSION['lock_error'] = "برای ارسال پیام، ابتدا روی لینک زیر کلیک کنید.";
            save_group($group);
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        // محدودیت ۱۵ پیام در حالت رایگان (برای هر کاربر در گروه) - فقط برای درخواست از هوش مصنوعی
        if ($is_ai_mention && $user_mode === 'free' && $member['msg_count'] >= 15) {
            $group['messages'][] = [
                "role" => "assistant",
                "content" => "❌ شما به حد مجاز ۱۵ پیام در این گروه رسیدید. برای ادامه، API خریداری کنید (حالت پرو).",
                "time" => date('H:i'),
                "pinned" => false
            ];
            save_group($group);
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        if ($is_ai_mention && $user_mode === 'free') $member['msg_count']++;

        $used_model = trim($_POST['selected_model'] ?? $saved_model);
        if (empty($used_model)) $used_model = $DEFAULT_MODEL;

        // ذخیره وضعیت تیک "فقط از دانش" در تنظیمات کاربر
        $use_knowledge_only = isset($_POST['knowledge_only']) && $_POST['knowledge_only'] === 'on';
        $settings = file_exists($settings_path) ? json_decode(file_get_contents($settings_path), true) : [];
        $settings['knowledge_only'] = $use_knowledge_only;
        file_put_contents($settings_path, json_encode($settings));

        // فایل‌ها فقط در حالت پرو
        $file_content = [];
        $file_meta = [];
        if ($user_mode === 'pro' && isset($_FILES['file']) && !empty($_FILES['file']['name'][0])) {
            foreach ($_FILES['file']['tmp_name'] as $i => $tmp) {
                if (!empty($tmp) && is_uploaded_file($tmp)) {
                    $name = $_FILES['file']['name'][$i] ?? "unknown";
                    $mime = $_FILES['file']['type'][$i] ?? "application/octet-stream";
                    $size = $_FILES['file']['size'][$i] ?? 0;
                    $file_meta[] = ["name" => $name, "type" => $mime, "size" => $size];
                    if (strpos($mime, 'image/') === 0) {
                        $data = @file_get_contents($tmp);
                        if ($data !== false) {
                            $base64 = base64_encode($data);
                            $file_content[] = ["type" => "image_url", "image_url" => ["url" => "data:{$mime};base64,{$base64}"]];
                        }
                    } else {
                        $content = @file_get_contents($tmp);
                        if ($content !== false) {
                            $file_content[] = ["type" => "text", "text" => "[File: {$name}]\n" . substr($content, 0, 5000)];
                        }
                    }
                }
            }
        } elseif ($user_mode === 'free' && isset($_FILES['file']) && !empty($_FILES['file']['name'][0])) {
            $group['messages'][] = [
                "role" => "assistant",
                "content" => "❌ ارسال فایل در حالت رایگان امکان‌پذیر نیست. لطفاً برای استفاده از این قابلیت، API خریداری کنید.",
                "time" => date('H:i'),
                "pinned" => false
            ];
            save_group($group);
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        // ذخیره پیام کاربر در گروه (همراه نام فرستنده)
        $umsg = [
            "role" => "user",
            "uid" => $uid,
            "username" => $username,
            "content" => $message,
            "time" => date('H:i'),
            "pinned" => false
        ];
        if (!empty($file_meta)) $umsg["files"] = $file_meta;
        $group['messages'][] = $umsg;

        // فقط در صورت منشن @amirgpt، هوش مصنوعی پاسخ می‌دهد؛ در غیر این صورت پیام فقط بین کاربران رد و بدل می‌شود
        if ($is_ai_mention) {
        // دانش شخصی هر کاربر (بر اساس UID و تنظیمات خودش)
        $knowledge_context = retrieve_knowledge_context($uid, $query, $knowledge_mode, $default_knowledge_file);
        $final_message = build_final_message($query, $knowledge_context, $use_knowledge_only);

        // ساخت پیام‌های API
        $api_msgs = [];
        if ($knowledge_context) {
            $api_msgs[] = ["role" => "system", "content" => "تو یک دستیار هوشمند و دقیق هستی. با دقت به اطلاعات داده شده توجه کن و پاسخ دقیق بده. اگر اطلاعات در متن‌های داده شده هست، حتماً بهش ارجاع بده."];
            $api_msgs[] = ["role" => "user", "content" => $final_message];
        } else {
            $api_msgs[] = ["role" => "system", "content" => "این یک گفتگوی گروهی است و چند کاربر در آن پیام می‌فرستند. نام هر فرستنده پیش از پیامش با قالب 'نام: پیام' آمده است. به آخرین پیام پاسخ بده."];
            foreach ($group['messages'] as $gm) {
                if (!isset($gm['role'])) continue;
                if ($gm['role'] === 'user') {
                    $sender = $gm['username'] ?? 'کاربر';
                    $api_msgs[] = ['role' => 'user', 'content' => $sender . ": " . ($gm['content'] ?? '')];
                } elseif ($gm['role'] === 'assistant') {
                    $api_msgs[] = ['role' => 'assistant', 'content' => $gm['content'] ?? ''];
                }
            }
        }

        // در حالت پرو با فایل، content آخرین پیام کاربر را به آرایه تبدیل می‌کنیم
        if ($user_mode === 'pro' && !empty($file_content)) {
            $last_idx = count($api_msgs) - 1;
            if ($api_msgs[$last_idx]['role'] === 'user' && is_string($api_msgs[$last_idx]['content'])) {
                $text_part = ["type" => "text", "text" => $api_msgs[$last_idx]['content']];
                $api_msgs[$last_idx]['content'] = array_merge([$text_part], $file_content);
            }
        }

        $assistant_reply = "❌ خطا در اتصال";
        if ($user_mode === 'free') {
            $api_key_to_use = $FREE_API_KEY;
            $api_url_to_use = $FREE_BASE_URL;
            $used_model = $FREE_MODEL;
        } else {
            $api_key_to_use = $api_key;
            $api_url_to_use = $API_BASE_URL;
        }

        if (!empty($api_key_to_use)) {
            $payload = json_encode([
                "model" => $used_model,
                "messages" => $api_msgs,
                "temperature" => 0.5,
                "max_tokens" => 4096
            ], JSON_UNESCAPED_UNICODE);

            $ch = curl_init($api_url_to_use);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Content-Type: application/json",
                "Authorization: Bearer $api_key_to_use"
            ]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_TIMEOUT, 120);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

            $response = curl_exec($ch);
            $curl_err = curl_error($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $res = json_decode($response ?: "", true);
            if (isset($res['choices'][0]['message']['content'])) {
                $assistant_reply = $res['choices'][0]['message']['content'];
                if ($use_knowledge_only && $knowledge_context) {
                    $assistant_reply .= "\n\n---\n📌 *پاسخ بر اساس منبع دانش داده شده است*";
                }
            } else {
                $assistant_reply = "❌ خطا در دریافت پاسخ";
                $extra = "";
                if (!empty($curl_err)) {
                    $extra = "\n(خطا: " . $curl_err . ")";
                } elseif ($http_code !== 200) {
                    $extra = "\n(وضعیت HTTP: " . $http_code . ")";
                    if (isset($res['error']['message'])) $extra .= "\n" . $res['error']['message'];
                }
                $is_access_error = ($http_code == 403 || $http_code == 404 || $http_code == 0 || !empty($curl_err));
                if ($is_access_error) {
                    $extra .= "\n\n⚠️ **به دلیل شرایط فعلی کشور، در صورت عدم دریافت پاسخ از پروکسی (proxy) استفاده کنید و یا VPN خود را در حالت پروکسی قرار دهید.**\nممنون از صبوری شما 🙏";
                }
                $assistant_reply .= $extra;
            }
        } else {
            $assistant_reply = "❌ ابتدا API Key را وارد و ذخیره کنید (حالت پرو)";
        }

        $group['messages'][] = [
            "role" => "assistant",
            "content" => $assistant_reply,
            "time" => date('H:i'),
            "pinned" => false
        ];

        // نمایش تبلیغ بعد از هر ۵ پیام (برای هر کاربر جداگانه)
        if ($user_mode === 'free') {
            $mc = $member['msg_count'];
            if ($mc > 0 && $mc % 5 == 0 && $mc != $member['last_ad_shown_count']) {
                $member['last_ad_shown_count'] = $mc;
                $_SESSION['show_ad_modal'] = true;
            }
        }
        } // پایان بلوک پاسخ هوش مصنوعی (منشن @amirgpt)

        save_group($group);
        $_SESSION['active_group'] = $gid;
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    // ========== ارسال پیام ==========
    if (isset($_POST['msg']) && trim($_POST['msg']) !== "") {
        if (!isset($chats[$current_chat])) $current_chat = array_key_first($chats);

        $message = trim($_POST['msg']);
        
        if ($user_mode === 'free' && !$chats[$current_chat]['unlocked']) {
            $_SESSION['lock_error'] = "برای ارسال پیام، ابتدا روی لینک زیر کلیک کنید.";
            $_SESSION['chat_id'] = $current_chat;
            file_put_contents($history_path, json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }
        
        if (!isset($chats[$current_chat]['user_msg_count'])) {
            $chats[$current_chat]['user_msg_count'] = 0;
        }
        $user_msg_count = &$chats[$current_chat]['user_msg_count'];

        if ($user_mode === 'free' && $user_msg_count >= 15) {
            $error_msg = "❌ به حد مجاز ۱۵ پیام در این چت رسیدید. لطفاً یک چت جدید باز کنید.";
            $chats[$current_chat][] = ["role" => "assistant", "content" => $error_msg];
            $_SESSION['chat_id'] = $current_chat;
            file_put_contents($history_path, json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        if ($user_mode === 'free') {
            $user_msg_count++;
        }

        $used_model = trim($_POST['selected_model'] ?? $saved_model);
        if (empty($used_model)) $used_model = $DEFAULT_MODEL;
        
        // دریافت وضعیت تیک "فقط از دانش"
        $use_knowledge_only = isset($_POST['knowledge_only']) && $_POST['knowledge_only'] === 'on';
        // ذخیره وضعیت تیک در تنظیمات
        $settings = [];
        if (file_exists($settings_path)) {
            $settings = json_decode(file_get_contents($settings_path), true);
        }
        $settings['knowledge_only'] = $use_knowledge_only;
        file_put_contents($settings_path, json_encode($settings));
        $knowledge_only = $use_knowledge_only;

        $knowledge_list = get_knowledge_list($uid);
        $has_knowledge_base = !empty($knowledge_list);
        
        $file_content = [];
        $file_meta = [];

        // ========== پردازش فایل‌ها فقط در حالت پرو ==========
        if ($user_mode === 'pro' && isset($_FILES['file']) && !empty($_FILES['file']['name'][0])) {
            foreach ($_FILES['file']['tmp_name'] as $i => $tmp) {
                if (!empty($tmp) && is_uploaded_file($tmp)) {
                    $name = $_FILES['file']['name'][$i] ?? "unknown";
                    $mime = $_FILES['file']['type'][$i] ?? "application/octet-stream";
                    $size = $_FILES['file']['size'][$i] ?? 0;
                    $file_meta[] = ["name" => $name, "type" => $mime, "size" => $size];
                    if (strpos($mime, 'image/') === 0) {
                        $data = @file_get_contents($tmp);
                        if ($data !== false) {
                            $base64 = base64_encode($data);
                            $file_content[] = ["type" => "image_url", "image_url" => ["url" => "data:{$mime};base64,{$base64}"]];
                        }
                    } else {
                        $content = @file_get_contents($tmp);
                        if ($content !== false) {
                            $file_content[] = ["type" => "text", "text" => "[File: {$name}]\n" . substr($content, 0, 5000)];
                        }
                    }
                }
            }
        } elseif ($user_mode === 'free' && isset($_FILES['file']) && !empty($_FILES['file']['name'][0])) {
            $assistant_reply = "❌ ارسال فایل در حالت رایگان امکان‌پذیر نیست. لطفاً برای استفاده از این قابلیت، API خریداری کنید.";
            $chats[$current_chat][] = ["role" => "assistant", "content" => $assistant_reply];
            $_SESSION['chat_id'] = $current_chat;
            file_put_contents($history_path, json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            header("Location: " . $_SERVER['PHP_SELF']);
            exit;
        }

        // ========== دریافت محتوای دانش بر اساس حالت ==========
        $knowledge_context = null;
        $knowledge_files_used = [];

        if ($knowledge_mode === 'custom') {
            // حالت دلخواه: از فایل‌های آپلود شده کاربر
            if ($has_knowledge_base) {
                $knowledge_context = search_knowledge_base_smart($uid, $message);
            }
        } else { // default
            if (!empty($default_knowledge_file)) {
                $default_file_path = __DIR__ . "/danesh/" . $default_knowledge_file;
                if (file_exists($default_file_path)) {
                    $knowledge_context = search_default_knowledge($default_knowledge_file, $message);
                }
            }
        }

        // آماده‌سازی پیام نهایی
        $final_message = $message;
        $source_files = [];

        if ($knowledge_context && !empty($knowledge_context['context'])) {
            $source_files = $knowledge_context['files'] ?? ['دانش'];
            $source_files_str = implode('، ', $source_files);
            
            if ($use_knowledge_only) {
                $final_message = "【سیستم】فقط بر اساس متن‌های زیر پاسخ بده. اگر پاسخ در این متن‌ها نبود، بگو 'اطلاعاتی در منبع دانش موجود نیست' و جواب نده.
                
📚 **متن‌های مرتبط از منبع دانش** (از فایل‌های: {$source_files_str}):
================
" . $knowledge_context['context'] . "
================

❓ **سوال کاربر**: {$message}

⚠️ مهم: فقط و فقط بر اساس متن‌های بالا پاسخ بده. حتی اگر خودت می‌دونی، از دانش شخصی استفاده نکن.";
            } else {
                $final_message = "【سیستم】ابتدا بر اساس متن‌های زیر پاسخ بده. اگر اطلاعات کافی نبود، می‌توانی از دانش عمومی خودت هم استفاده کنی.
                
📚 **متن‌های مرتبط از منبع دانش** (از فایل‌های: {$source_files_str}):
================
" . $knowledge_context['context'] . "
================

❓ **سوال کاربر**: {$message}

لطفاً پاسخ بده. اگر پاسخ در منبع دانش بود، بگو از کدام فایل پیدا شده است.";
            }
        }

        // ذخیره پیام کاربر
        $msg_data = ["role" => "user", "content" => $message];
        if (!empty($file_meta)) {
            $msg_data["files"] = $file_meta;
        }
        $chats[$current_chat][] = $msg_data;

        // ساخت لیست پیام‌ها برای API
        $api_msgs = [];
        
        if ($knowledge_context) {
            $api_msgs[] = ["role" => "system", "content" => "تو یک دستیار هوشمند و دقیق هستی. با دقت به اطلاعات داده شده توجه کن و پاسخ دقیق بده. اگر اطلاعات در متن‌های داده شده هست، حتماً بهش ارجاع بده."];
            $api_msgs[] = ["role" => "user", "content" => $final_message];


        } else {
             foreach ($chats[$current_chat] as $msg) {
                 if (isset($msg['role']) && $msg['role'] !== 'system') {
                     $api_msgs[] = [
                    'role'    => $msg['role'],
                    'content' => $msg['content']
                ];
            }
        }
    }
            
        // در حالت پرو، اگر فایل داریم، content را به آرایه تبدیل می‌کنیم
        if ($user_mode === 'pro' && !empty($file_content)) {
            $last_idx = count($api_msgs) - 1;
            if ($api_msgs[$last_idx]['role'] === 'user') {
                if (is_string($api_msgs[$last_idx]['content'])) {
                    $text_part = ["type" => "text", "text" => $api_msgs[$last_idx]['content']];
                    $content_array = array_merge([$text_part], $file_content);
                    $api_msgs[$last_idx]['content'] = $content_array;
                }
            }
        }

        $assistant_reply = "❌ خطا در اتصال";

        if ($user_mode === 'free') {
            $api_key_to_use = $FREE_API_KEY;
            $api_url_to_use = $FREE_BASE_URL;
            $used_model = $FREE_MODEL;
        } else {
            $api_key_to_use = $api_key;
            $api_url_to_use = $API_BASE_URL;
        }

        if (!empty($api_key_to_use)) {
            $payload = json_encode([
                "model" => $used_model,
                "messages" => $api_msgs,
                "temperature" => 0.5,
                "max_tokens" => 4096
            ], JSON_UNESCAPED_UNICODE);

            $ch = curl_init($api_url_to_use);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Content-Type: application/json",
                "Authorization: Bearer $api_key_to_use"
            ]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_TIMEOUT, 120);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

            $response = curl_exec($ch);
            $curl_err = curl_error($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $res = json_decode($response ?: "", true);

            if (isset($res['choices'][0]['message']['content'])) {
                $assistant_reply = $res['choices'][0]['message']['content'];
                if ($use_knowledge_only && $knowledge_context) {
                    $assistant_reply .= "\n\n---\n📌 *پاسخ بر اساس منبع دانش داده شده است*";
                }
            } else {
                $assistant_reply = "❌ خطا در دریافت پاسخ";
                $extra = "";
                if (!empty($curl_err)) {
                    $extra = "\n(خطا: " . $curl_err . ")";
                } elseif ($http_code !== 200) {
                    $extra = "\n(وضعیت HTTP: " . $http_code . ")";
                    if (isset($res['error']['message'])) {
                        $extra .= "\n" . $res['error']['message'];
                    }
                }
                $is_access_error = (
                    $http_code == 403 ||
                    $http_code == 404 ||
                    $http_code == 0 ||
                    !empty($curl_err)
                );
                if ($is_access_error) {
                    $extra .= "\n\n⚠️ **به دلیل شرایط فعلی کشور، در صورت عدم دریافت پاسخ از پروکسی (proxy) استفاده کنید و یا VPN خود را در حالت پروکسی قرار دهید.**\nممنون از صبوری شما 🙏";
                }
                $assistant_reply .= $extra;
            }
        } else {
            $assistant_reply = "❌ ابتدا API Key را وارد و ذخیره کنید (حالت پرو)";
        }

        $assistant_msg = ["role" => "assistant", "content" => $assistant_reply];
        $chats[$current_chat][] = $assistant_msg;

        if ($user_mode === 'free') {
            $msg_count = $chats[$current_chat]['user_msg_count'];
            if ($msg_count > 0 && $msg_count % 5 == 0 && $msg_count != $chats[$current_chat]['last_ad_shown_count']) {
                $chats[$current_chat]['last_ad_shown_count'] = $msg_count;
                $_SESSION['show_ad_modal'] = true;
            }
        }
    }

    $_SESSION['chat_id'] = $current_chat;
    file_put_contents($history_path, json_encode($chats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

// ===== نمایش خطای قفل و تبلیغ =====
$lock_error = $_SESSION['lock_error'] ?? null;
unset($_SESSION['lock_error']);
$show_ad = $_SESSION['show_ad_modal'] ?? false;
unset($_SESSION['show_ad_modal']);

// ===== خواندن تبلیغات تصادفی از پوشه ad =====
$ad_image = '';
$ad_link = '#';
$ad_dir = __DIR__ . '/ad';
if (is_dir($ad_dir)) {
    $ad_files = glob($ad_dir . '/*.png');
    if (!empty($ad_files)) {
        $random_ad = $ad_files[array_rand($ad_files)];
        $ad_image = 'ad/' . basename($random_ad); // مسیر عکس
        $ad_link = 'https://' . basename($random_ad, '.png'); // حذف .png برای ساخت لینک
    }
}

// ===== لیست فایل‌های دانش پیش‌فرض =====
$default_files = get_default_knowledge_files();

?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
  <title>Amir GPT - امیر جی پی تی</title>
  <link rel="icon" type="image/png" sizes="32x32" href="icon-32.png">
  <link rel="icon" type="image/png" sizes="192x192" href="icon-192.png">
  <link rel="apple-touch-icon" sizes="180x180" href="apple-touch-icon.png">
  <link rel="manifest" href="manifest.json">
  <meta name="theme-color" content="#0e1117">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/highlight.js@11.9.0/styles/github-dark.min.css">


  <!-- MathJax برای رندر فرمول‌های ریاضی -->
<script>
  MathJax = {
    tex: {
      inlineMath: [['$', '$'], ['\\(', '\\)']],
      displayMath: [['$$', '$$'], ['\\[', '\\]']],
      processEscapes: true
    },
    svg: {
      fontCache: 'global'
    }
  };
</script>
<script src="https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-svg.js" id="MathJax-script" async></script>

  <style>
    /* ======== متغیرهای تم (پیش‌فرض دارک) ======== */
    :root {
      --bg: #0e1117;
      --side: #1a1c23;
      --user-msg: #262730;
      --ai-msg: #1e1e1e;
      --text: #ffffff;
      --border: #444;
      --link: #93c5fd;
      --btn-outline: #444;
      --input-bg: #262730;
    }
    body.theme-light {
      --bg: #f1f5f9;
      --side: #e2e8f0;
      --user-msg: #d1d5db;
      --ai-msg: #e5e7eb;
      --text: #0f172a;
      --border: #9ca3af;
      --link: #2563eb;
      --btn-outline: #9ca3af;
      --input-bg: #f8fafc;
    }
    body.theme-blue {
      --bg: #0c1a2e;
      --side: #122b44;
      --user-msg: #1a3a5c;
      --ai-msg: #0f2840;
      --text: #e0f2fe;
      --border: #3b82f6;
      --link: #60a5fa;
      --btn-outline: #3b82f6;
      --input-bg: #1a3a5c;
    }
    body.theme-green {
      --bg: #0a1f1a;
      --side: #0f2e26;
      --user-msg: #164d3a;
      --ai-msg: #0d352a;
      --text: #d1fae5;
      --border: #10b981;
      --link: #34d399;
      --btn-outline: #10b981;
      --input-bg: #164d3a;
    }
    body.theme-purple {
      --bg: #1a0f2e;
      --side: #2d1b4e;
      --user-msg: #3b2366;
      --ai-msg: #241a3a;
      --text: #ede9fe;
      --border: #8b5cf6;
      --link: #a78bfa;
      --btn-outline: #8b5cf6;
      --input-bg: #3b2366;
    }
    body.theme-red {
      --bg: #2e0f0f;
      --side: #4a1a1a;
      --user-msg: #662222;
      --ai-msg: #3d1a1a;
      --text: #fecaca;
      --border: #ef4444;
      --link: #f87171;
      --btn-outline: #ef4444;
      --input-bg: #662222;
    }

    body { background: var(--bg); color: var(--text); font-size: 14px; overflow-x: hidden; }
    a { color: var(--link); }
    .sidebar { background: var(--side); width: 280px; height: 100vh; position: fixed; right: -280px; top: 0; z-index: 1050; transition: .3s; padding: 20px; box-shadow: -5px 0 15px rgba(0,0,0,.5); display: flex; flex-direction: column; }
    .sidebar.active { right: 0; }
    .chat-list { flex-grow: 1; overflow-y: auto; max-height: 100%; }
    @media (min-width: 992px) { .sidebar { right: 0; } .main { margin-right: 280px; } .menu-trigger { display: none; } }
    .overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,.7); z-index: 1040; }
    .overlay.active { display: block; }
    .menu-trigger { position: fixed; top: 15px; right: 15px; z-index: 1001; font-size: 24px; cursor: pointer; user-select: none; }
    .three-dots { cursor: pointer; font-size: 24px; color: var(--text); padding: 0 10px; line-height: 1; user-select: none; }
    .dropdown { position: relative; }
    .support-dropdown-menu { display: none; position: absolute; top: 35px; left: 0; background: var(--side); border: 1px solid var(--border); border-radius: 8px; z-index: 1000; min-width: 180px; box-shadow: 0 4px 12px rgba(0,0,0,0.5); }
    .support-dropdown-menu a { display: block; padding: 10px 15px; color: var(--text); text-decoration: none; font-size: 13px; transition: 0.2s; }
    .support-dropdown-menu a:hover { background: #3d3f4d; border-radius: 8px; }
    .support-dropdown-menu.show { display: block; }
    .main { padding: 15px; padding-bottom: 150px; min-height: 100vh; }
    .bubble { padding: 12px 16px; border-radius: 15px; margin-bottom: 15px; max-width: 95%; word-wrap: break-word; line-height: 1.8; position: relative; }
    .user { background: var(--user-msg); margin-right: auto; border-bottom-left-radius: 2px; }
    .assistant { background: var(--ai-msg); border: 1px solid var(--border); margin-left: auto; border-bottom-right-radius: 2px; }
    .md p { margin: 0 0 10px; }
    .md ul, .md ol { margin: 8px 0 8px 20px; padding: 0 18px 0 0; }
    .md li { margin: 4px 0; }
    .md strong { font-weight: 700; }
    .md code:not(pre code) { background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.10); padding: 2px 6px; border-radius: 8px; font-family: monospace; font-size: .92em; }
    .code-wrap { position: relative; margin: 10px 0 14px; }
    .code-wrap pre { margin: 0; border-radius: 12px; overflow: auto; }
    .copy-btn { position: absolute; top: 8px; left: 8px; font-size: 12px; padding: 4px 10px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.18); background: rgba(0,0,0,0.35); color: #fff; cursor: pointer; backdrop-filter: blur(6px); }
    .bottom-bar { position: fixed; bottom: 0; right: 0; left: 0; background: var(--bg); padding: 15px; z-index: 1000; border-top: 1px solid rgba(255,255,255,0.06); }
    @media (min-width: 992px) { .bottom-bar { right: 280px; } }
    .input-box { background: var(--input-bg) !important; border: 1px solid var(--border) !important; color: var(--text) !important; border-radius: 25px !important; padding: 10px 20px !important; }
    .typing-indicator { display: none; padding: 12px 16px; border-radius: 15px; margin-bottom: 15px; max-width: 95%; background: var(--ai-msg); border: 1px solid var(--border); margin-left: auto; border-bottom-right-radius: 2px; }
    .typing-dots { display: inline-flex; align-items: center; gap: 4px; margin-right: 8px; }
    .typing-dots span { width: 8px; height: 8px; background: #9ca3af; border-radius: 50%; display: inline-block; animation: bounce 1.4s infinite ease-in-out both; }
    .typing-dots span:nth-child(1){ animation-delay: -0.32s; }
    .typing-dots span:nth-child(2){ animation-delay: -0.16s; }
    @keyframes bounce { 0%, 80%, 100% { transform: scale(0.7); opacity: 0.5; } 40% { transform: scale(1); opacity: 1; } }
    .file-attachments { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
    .file-attachment-item { display: inline-flex; align-items: center; gap: 6px; background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 10px; padding: 6px 10px; font-size: 12px; color: #cbd5e1; max-width: 200px; }
    .file-icon { font-size: 14px; flex-shrink: 0; }
    .file-name-small { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex-grow: 1; }
    .file-size { font-size: 11px; color: #94a3b8; flex-shrink: 0; }
    .knowledge-section { border-top: 1px solid var(--border); margin-top: 15px; padding-top: 15px; }
    .knowledge-header { display: flex; align-items: center; justify-content: space-between; cursor: pointer; padding: 8px 0; user-select: none; }
    .knowledge-header h6 { margin: 0; display: flex; align-items: center; gap: 8px; }
    .knowledge-arrow { transition: transform 0.3s; font-size: 14px; }
    .knowledge-arrow.collapsed { transform: rotate(-90deg); }
    .knowledge-content { max-height: 300px; overflow-y: auto; transition: max-height 0.3s ease; }
    .knowledge-content.collapsed { max-height: 0; overflow: hidden; }
    .knowledge-file-item { display: flex; align-items: center; justify-content: space-between; padding: 6px 0; font-size: 11px; border-bottom: 1px solid var(--border); }
    .knowledge-toggle { display: flex; align-items: center; gap: 10px; margin: 10px 0; padding: 8px; background: var(--side); border-radius: 10px; }
    .knowledge-toggle label { font-size: 12px; cursor: pointer; }
    .knowledge-toggle input { width: 18px; height: 18px; cursor: pointer; }
    .badge-smart { background: #8b5cf6; color: white; font-size: 10px; padding: 2px 6px; border-radius: 20px; margin-right: 8px; }
    .dropdown-menu-custom { background: var(--side); border: 1px solid var(--border); border-radius: 12px; overflow: hidden; box-shadow: 0 8px 20px rgba(0,0,0,0.5); }
    .model-option { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 12px; border-bottom: 1px solid var(--border); cursor: default; }
    .model-name { text-align: left; direction: ltr; font-family: monospace; font-size: 13px; flex-grow: 1; cursor: pointer; }
    .model-status { font-size: 14px; width: 24px; text-align: center; }
    .model-test-btn { background: none; border: none; color: #9ca3af; cursor: pointer; font-size: 14px; padding: 0 4px; border-radius: 6px; transition: 0.2s; }
    .model-test-btn:hover { background: #3d3f4d; color: white; }
    .model-option.active { background: #0d6efd; color: white; }
    .model-option.active .model-test-btn { color: white; }
    .model-error-message { text-align: center; padding: 12px; color: #f87171; font-size: 12px; background: #1f2128; }
    .mode-toggle-group { margin-bottom: 12px; }
    .mode-toggle-group .btn { font-size: 13px; flex: 1; }
    .lock-message { background: #1f2937; border: 1px solid #f59e0b; border-radius: 12px; padding: 15px; margin-bottom: 15px; text-align: center; }
    .lock-message a { color: #fbbf24; font-weight: bold; text-decoration: underline; cursor: pointer; }
    .lock-message .btn-unlock { background: #f59e0b; border: none; color: #000; padding: 6px 18px; border-radius: 20px; font-weight: bold; transition: 0.2s; }
    .lock-message .btn-unlock:hover { background: #d97706; }
    .ad-modal .modal-content { background: var(--side); border: 2px solid #f59e0b; border-radius: 16px; }
    .ad-modal .modal-header { border-bottom: 1px solid var(--border); padding: 10px 16px; }
    .ad-modal .modal-body { padding: 20px; text-align: center; }
    .ad-modal .modal-body img { max-width: 100%; border-radius: 12px; margin-bottom: 16px; cursor: pointer; }
    .ad-modal .btn-ad { margin: 8px 4px; border-radius: 30px; padding: 8px 20px; font-size: 14px; }
    .ad-modal .ad-small-text { font-size: 12px; color: #9ca3af; margin-top: 12px; }
    .ad-modal .ad-small-text a { color: #fbbf24; text-decoration: underline; }
    .input-disabled { opacity: 0.5; pointer-events: none; }
    .search-result-item:hover { background: #2d2f39; }
    .pinned-floating-bar {
      position: sticky;
      top: 0;
      z-index: 999;
      background: var(--side);
      border-bottom: 2px solid var(--border);
      padding: 8px 12px;
      margin-bottom: 10px;
      border-radius: 0 0 12px 12px;
      display: none;
      flex-wrap: wrap;
      align-items: center;
      gap: 8px;
      box-shadow: 0 4px 8px rgba(0,0,0,0.3);
    }
    .pinned-floating-bar .pinned-item {
      background: var(--user-msg);
      border-radius: 20px;
      padding: 4px 12px;
      font-size: 13px;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      max-width: 200px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      border: 1px solid var(--border);
    }
    .pinned-floating-bar .pinned-item .unpin-btn {
      background: none;
      border: none;
      color: #f87171;
      cursor: pointer;
      font-size: 14px;
      padding: 0 2px;
    }
    .pinned-floating-bar .pinned-item .unpin-btn:hover { color: #ef4444; }
    .custom-context-menu {
      display: none;
      position: fixed;
      background: var(--side);
      border: 1px solid var(--border);
      border-radius: 10px;
      box-shadow: 0 4px 15px rgba(0,0,0,0.5);
      z-index: 9999;
      min-width: 150px;
      padding: 6px 0;
    }
    .custom-context-menu .ctx-item {
      padding: 8px 16px;
      cursor: pointer;
      color: var(--text);
      font-size: 14px;
      display: flex;
      align-items: center;
      gap: 8px;
      transition: 0.15s;
    }
    .custom-context-menu .ctx-item:hover { background: #3d3f4d; }
    .custom-context-menu .ctx-item.danger { color: #f87171; }
    .modal-content { background: var(--side); color: var(--text); border: 1px solid var(--border); }
    .modal-header { border-bottom: 1px solid var(--border); }
    .modal-footer { border-top: 1px solid var(--border); }
    .modal .btn-close { filter: invert(1); }
    .debug-modal-output { background: var(--ai-msg); padding: 10px; border-radius: 8px; max-height: 400px; overflow-y: auto; white-space: pre-wrap; }
    /* استایل انتخاب فایل پیش‌فرض */
    .default-file-list { max-height: 150px; overflow-y: auto; }
    .default-file-item { display: flex; align-items: center; padding: 6px 0; border-bottom: 1px solid var(--border); }
    .default-file-item .file-name { flex: 1; font-size: 12px; }
    .default-file-item .btn-select-file { font-size: 11px; padding: 2px 10px; border-radius: 15px; }
    .selected-default-file { background: #0d6efd; color: white; border-radius: 4px; padding: 2px 8px; font-size: 12px; }
    .knowledge-mode-toggle { display: flex; gap: 8px; margin-bottom: 10px; }
    .knowledge-mode-toggle .btn { font-size: 12px; padding: 4px 12px; flex: 1; }
  </style>
</head>
<body class="theme-<?= htmlspecialchars($theme) ?>">

<div class="overlay" onclick="toggleMenu()"></div>
<div class="menu-trigger" onclick="toggleMenu()">☰</div>

<!-- Sidebar -->
<div class="sidebar" id="sidebar">
  <div class="d-flex justify-content-between align-items-center mb-4">
    <h5 class="m-0">🤖 Amir GPT <span class="badge-smart">امیر جی پی تی</span></h5>
    <div class="dropdown">
      <div class="three-dots" id="supportMenuBtn" onclick="toggleSupportMenu(event)">⋮</div>
      <div class="support-dropdown-menu" id="supportDropdown">
        <a href="#" onclick="event.preventDefault(); openThemeModal();">🎨 تغییر تم</a>
        <a href="#" onclick="event.preventDefault(); openDebugModal();">🛠 دیباگ کد</a>
        <hr style="border-color:var(--border); margin:6px 0;">
        <a href="https://daramet.com/Mr_ciah" target="_blank">حمایت از سازنده ♥️</a>
        <a href="https://ble.ir/AmirGPTir_bot" target="_blank">ربات بله 🤖</a>
        <a href="http://amirgpt.ir/AmirGPT.apk" target="_blank">دانلود نرم‌افزار 📱</a>
        <a href="https://amirgpt.ir/index.html" target="_blank">️مزاحم یاب 🥸</a>
        <a href="https://amirgpt.ir/arz.html" target="_blank">قیمت ارز ها 🪙</a>
      </div>
    </div>
  </div>

<!--//برای حریم خصوصی-->
<!--//<a href="https://sia26901.github.io/privacy/" target="_blank">حریم خصوصی 🔒</a>-->

  <form method="POST" class="mode-toggle-group">
    <div class="btn-group w-100" role="group">
      <button type="submit" name="switch_mode" value="pro" class="btn btn-sm <?= $user_mode === 'pro' ? 'btn-primary' : 'btn-outline-secondary' ?>">⭐ پرو</button>
      <button type="submit" name="switch_mode" value="free" class="btn btn-sm <?= $user_mode === 'free' ? 'btn-success' : 'btn-outline-secondary' ?>">🆓 رایگان</button>
    </div>
  </form>

  <?php if ($user_mode === 'pro'): ?>
    <form method="POST" class="mb-3">
      <div class="input-group mb-2">
        <input type="password" name="api_key" class="form-control form-control-sm bg-dark text-white border-secondary" 
               placeholder="API Key..." value="<?= htmlspecialchars($api_key) ?>">
      </div>
      <button type="submit" name="save_api" class="btn btn-primary btn-sm w-100 mb-2">💾 ذخیره API</button>
      <button type="button" class="btn btn-warning btn-sm w-100 mb-2" data-bs-toggle="modal" data-bs-target="#buyM">🛒 خرید API</button>
    </form>
    <div class="text-center mb-3" style="font-size: 13px; color: #aaa;">
       💰 اعتبار: <strong id="balance-display"><?= $remaining_messages ?></strong>
    </div>
  <?php else: ?>
    <div class="alert alert-info alert-sm text-center p-2 mb-3" style="font-size: 13px;">
      🔓 حالت رایگان - محدودیت ۱۵ پیام در هر چت
    </div>
  <?php endif; ?>

  <form method="POST" class="mb-2">
    <button type="submit" name="new_chat" class="btn btn-outline-light btn-sm w-100">➕ چت جدید</button>
  </form>

  <!-- دکمه گروه جدید (چت گروهی) -->
  <div class="mb-3">
    <button type="button" id="new-group-btn" class="btn btn-outline-info btn-sm w-100"
            data-has-username="<?= !empty($current_username) ? '1' : '0' ?>">👥 گروه جدید</button>
  </div>

  <!-- لیست گروه‌ها -->
  <?php if (!empty($user_groups)): ?>
  <div class="group-list mb-3">
    <div style="font-size:12px; color:#aaa; margin-bottom:6px;">👥 گروه‌های من</div>
    <?php foreach ($user_groups as $gid => $ginfo): ?>
      <div class="d-flex align-items-center mb-2 gap-2">
        <form method="POST" style="flex-shrink:0;" onsubmit="return confirm('از این گروه خارج می‌شوید؟');">
          <input type="hidden" name="del_group" value="<?= htmlspecialchars($gid) ?>">
          <button type="submit" class="btn btn-sm p-0 border-0" style="color:#666;" title="خروج از گروه">🚪</button>
        </form>
        <button type="button" class="btn btn-sm p-0 border-0 invite-group-btn" style="color:#3b82f6;" data-group="<?= htmlspecialchars($gid) ?>" title="کپی لینک دعوت">🔗</button>
        <form method="POST" class="flex-grow-1">
          <input type="hidden" name="sel_group" value="<?= htmlspecialchars($gid) ?>">
          <button type="submit" class="btn btn-sm w-100 text-end <?= ($active_group_id === $gid) ? 'btn-info' : 'btn-dark' ?>" style="font-size:13px;">
            👥 <?= htmlspecialchars($ginfo['name']) ?>
            <span style="font-size:10px; color:#aaa;">(<?= $ginfo['members'] ?> نفر)</span>
          </button>
        </form>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <!-- بخش جستجوی پیشرفته -->
  <div class="mb-3">
    <input type="text" id="search-chat-input" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="🔍 جستجو در چت‌ها...">
    <div id="search-results" style="max-height: 200px; overflow-y: auto; margin-top: 6px; display: none;"></div>
  </div>

  <div class="chat-list">
    <?php foreach ($chats as $name => $data): ?>
      <div class="d-flex align-items-center mb-2 gap-2">
         <form method="POST" style="flex-shrink:0;">
            <input type="hidden" name="del_chat" value="<?= htmlspecialchars($name) ?>">
            <button type="submit" class="btn btn-sm p-0 border-0" style="color:#666;">🗑️</button>
         </form>
         <button class="btn btn-sm p-0 border-0 share-chat-btn" style="color:#3b82f6;" data-chat="<?= htmlspecialchars($name) ?>" title="اشتراک‌گذاری چت">🔗</button>
         <form method="POST" class="flex-grow-1">
            <input type="hidden" name="sel_chat" value="<?= htmlspecialchars($name) ?>">
            <button type="submit" class="btn btn-sm w-100 text-end <?= ($current_chat === $name) ? 'btn-secondary' : 'btn-dark' ?>" style="font-size:13px;">
              <?= htmlspecialchars($name) ?>
              <?php if ($user_mode === 'free'): ?>
                <span style="font-size:10px; color: #aaa;">(<?= $data['user_msg_count'] ?? 0 ?>/15)</span>
                <?php if (!$data['unlocked']): ?>
                  <span style="font-size:10px; color: #f59e0b;">🔒</span>
                <?php endif; ?>
              <?php endif; ?>
            </button>
         </form>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- بخش منبع دانش -->
  <div class="knowledge-section">
    <div class="knowledge-header" onclick="toggleKnowledgePanel()">
      <h6>
        <span class="knowledge-arrow collapsed" id="knowledgeArrow">▼</span>
        📚 منبع دانش
      </h6>
    </div>
    
    <div id="knowledgeContent" class="knowledge-content collapsed">
      <!-- انتخاب حالت دانش -->
      <form method="POST" class="knowledge-mode-toggle">
        <button type="submit" name="knowledge_mode" value="custom" class="btn btn-sm <?= $knowledge_mode === 'custom' ? 'btn-primary' : 'btn-outline-secondary' ?>">📂 دلخواه</button>
        <button type="submit" name="knowledge_mode" value="default" class="btn btn-sm <?= $knowledge_mode === 'default' ? 'btn-primary' : 'btn-outline-secondary' ?>">🏷️ پیش‌فرض</button>
      </form>

      <!--<?php if ($knowledge_mode === 'custom'): ?>-->
        <!-- حالت دلخواه: آپلود و لیست فایل‌های کاربر -->
        <!--<div class="knowledge-toggle">-->
        <!--  <input type="checkbox" id="knowledge-only-toggle" <?= $knowledge_only ? 'checked' : '' ?>>-->
        <!--  <label for="knowledge-only-toggle">🎯 فقط از منبع دانش پاسخ بده</label>-->
        <!--</div>-->
        
        <form method="POST" enctype="multipart/form-data" class="mb-2">
          <input type="file" name="knowledge_file" class="form-control form-control-sm bg-dark text-white border-secondary mb-2" accept=".txt,.pdf,.docx,.csv">
          <button type="submit" name="upload_knowledge" class="btn btn-success btn-sm w-100">📤 آپلود به دانش</button>
        </form>
        
        <div id="knowledge-files-list" style="max-height: 200px; overflow-y: auto;">
          <?php
          $knowledge_files = get_knowledge_list($uid);
          foreach ($knowledge_files as $fid => $finfo):
          ?>
          <div class="knowledge-file-item">
            <span style="flex:1; overflow:hidden; text-overflow:ellipsis;">📄 <?= htmlspecialchars(mb_substr($finfo['name'], 0, 20)) ?></span>
            <span style="font-size:10px; color:#666;"><?= round($finfo['size']/1024,1) ?>KB</span>
            <form method="POST" style="margin:0;">
              <input type="hidden" name="delete_knowledge" value="<?= htmlspecialchars($fid) ?>">
              <button type="submit" class="btn btn-sm p-0 text-danger" style="font-size:16px;">🗑️</button>
            </form>
          </div>
          <?php endforeach; ?>
          <?php if (empty($knowledge_files)): ?>
            <div class="text-center text-muted small p-2">هیچ فایلی آپلود نشده</div>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <!-- حالت پیش‌فرض: لیست فایل‌های موجود در پوشه danesh -->
        <!--<div class="knowledge-toggle">-->
        <!--  <input type="checkbox" id="knowledge-only-toggle" <?= $knowledge_only ? 'checked' : '' ?>>-->
        <!--  <label for="knowledge-only-toggle">🎯 فقط از منبع دانش پاسخ بده</label>-->
        <!--</div>-->
        
        <div style="font-size:12px; margin-bottom:8px; color:#aaa;">
          فایل دانش پیش‌فرض را انتخاب کنید:
        </div>
        <div class="default-file-list">
          <?php if (empty($default_files)): ?>
            <div class="text-muted small">هیچ فایلی در پوشه danesh یافت نشد.</div>
          <?php else: ?>
            <?php foreach ($default_files as $file): ?>
              <div class="default-file-item d-flex align-items-center justify-content-between">
                <span class="file-name">📄 <?= htmlspecialchars($file) ?></span>
                <?php if ($default_knowledge_file === $file): ?>
                  <span class="selected-default-file">✅ انتخاب شده</span>
                <?php else: ?>
                  <form method="POST" style="margin:0;">
                    <input type="hidden" name="select_default_knowledge" value="<?= htmlspecialchars($file) ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary btn-select-file">انتخاب</button>
                  </form>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
        <?php if (!empty($default_knowledge_file)): ?>
          <div class="small text-info mt-2">📌 فایل انتخاب‌شده: <?= htmlspecialchars($default_knowledge_file) ?></div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php
// ===== تعیین وضعیت نمایش: گروه یا چت فردی =====
if ($in_group) {
    $current_member = $active_group['members'][$uid];
    $is_locked_now = ($user_mode === 'free' && empty($current_member['unlocked']));
} else {
    $is_locked_now = ($user_mode === 'free' && isset($chats[$current_chat]) && !$chats[$current_chat]['unlocked']);
}
?>
<div class="main">
  <?php if ($in_group): ?>
    <div class="group-title-bar text-center mb-3" style="font-size:14px; color:var(--text); background:var(--side); border:1px solid var(--border); border-radius:12px; padding:8px;">
      👥 <strong><?= htmlspecialchars($active_group['name']) ?></strong>
      <span style="font-size:11px; color:#aaa;">(<?= count($active_group['members']) ?> عضو)</span>
      <?php if ($user_mode === 'free'): ?>
        <span style="font-size:10px; color:#aaa;">— پیام‌های شما: <?= $current_member['msg_count'] ?? 0 ?>/15</span>
      <?php endif; ?>
    </div>

    <!-- بخش دعوت به گروه: کپی و اشتراک‌گذاری لینک -->
    <div id="group-invite-box" class="group-invite-box text-center mb-3" data-group="<?= htmlspecialchars($active_group_id) ?>"
         style="background:var(--side); border:1px solid var(--border); border-radius:12px; padding:12px;">
      <div style="font-size:13px; color:var(--text); margin-bottom:8px;">
        📨 <strong>دعوت اعضای جدید</strong><br>
        <span style="font-size:12px; color:#aaa;">لینک گروه را برای کسانی که می‌خواهند به گروه بپیوندند بفرستید.</span>
      </div>
      <div id="group-invite-link" class="group-invite-link"
           style="font-size:12px; color:#3b82f6; word-break:break-all; background:var(--bg); border:1px dashed var(--border); border-radius:8px; padding:6px 8px; margin-bottom:8px;"></div>
      <div class="d-flex gap-2 justify-content-center">
        <button type="button" id="group-copy-link-btn" class="btn btn-sm btn-outline-primary" style="border-radius:20px; font-size:12px;">📋 کپی لینک</button>
        <button type="button" id="group-share-link-btn" class="btn btn-sm btn-outline-info" style="border-radius:20px; font-size:12px;">🔗 اشتراک‌گذاری</button>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($user_mode === 'pro'): ?>
    <div class="d-flex justify-content-center mb-3 position-relative">
      <button id="model-menu-btn" class="btn btn-sm btn-outline-secondary" style="border-radius: 20px; font-size: 12px; padding: 6px 16px;">
        🤖 <span id="current-model-name"><?= htmlspecialchars($saved_model) ?></span> ▼
      </button>
      <div id="model-dropdown-menu" class="dropdown-menu-custom" style="display: none; position: absolute; top: 35px; left: auto; right: auto; min-width: 250px; z-index: 1050;">
        <div style="max-height: 300px; overflow-y: auto;">
          <div id="model-list-container"></div>
        </div>
        <hr class="my-1" style="border-color: #444;">
        <div class="px-2 py-2">
          <button id="dropdown-test-model" class="btn btn-sm btn-outline-info w-100 mb-1" style="font-size: 11px;">🔍 تست مدل فعلی</button>
          <button id="dropdown-refresh-models" class="btn btn-sm btn-outline-warning w-100 mb-1" style="font-size: 11px;">🔄 بروزرسانی لیست</button>
          <form method="POST" id="dropdown-save-form">
            <input type="hidden" name="selected_model" id="dropdown-selected-model-input" value="<?= htmlspecialchars($saved_model) ?>">
            <button type="submit" name="save_model_preference" class="btn btn-sm btn-outline-success w-100" style="font-size: 11px;">💾 ذخیره به عنوان پیش‌فرض</button>
          </form>
        </div>
      </div>
    </div>
  <?php else: ?>
    <div class="text-center mb-3" style="font-size: 13px; color: #aaa;">
      🆓 مدل رایگان
    </div>
  <?php endif; ?>

  <div class="container-fluid" id="chat-box">
    <!-- Floating bar for pinned messages (compact) -->
    <div id="pinned-floating-bar" class="pinned-floating-bar">
      <span style="font-weight:bold; font-size:13px;">📌</span>
      <div id="pinned-items-container" style="display:flex; flex-wrap:wrap; gap:6px; flex:1;"></div>
    </div>

    <?php if ($in_group): ?>
      <?php foreach ($active_group['messages'] as $idx => $m): ?>
        <?php if (!isset($m['role'])) continue; ?>
        <div class="bubble <?= htmlspecialchars($m['role'] ?? 'assistant') ?>" data-index="<?= $idx ?>" data-group="<?= htmlspecialchars($active_group_id) ?>" style="position:relative;">
          <?php if ($m['role'] === 'user' && !empty($m['username'])): ?>
            <div class="group-sender" style="font-size:11px; font-weight:bold; color:#3b82f6; margin-bottom:4px;">
              <?= htmlspecialchars($m['username']) ?><?= (isset($m['uid']) && $m['uid'] === $uid) ? ' (شما)' : '' ?>
            </div>
          <?php endif; ?>
          <div class="md msg-content" data-raw="<?= htmlspecialchars($m['content'] ?? '', ENT_QUOTES) ?>"></div>
          <?php if (isset($m['files']) && !empty($m['files']) && $m['role'] === 'user'): ?>
            <div class="file-attachments">
              <?php foreach ($m['files'] as $f): ?>
                <div class="file-attachment-item">
                  <span class="file-icon"><?= strpos($f['type'], 'image/') === 0 ? '🖼️' : '📄' ?></span>
                  <span class="file-name-small"><?= htmlspecialchars($f['name']) ?></span>
                  <span class="file-size"><?= round($f['size'] / 1024, 1) ?> KB</span>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if (isset($m['pinned']) && $m['pinned'] === true): ?>
            <span style="position:absolute; top:8px; left:8px; font-size:16px; color:#fbbf24;">📌</span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php elseif (isset($chats[$current_chat])): ?>
      <?php foreach ($chats[$current_chat] as $idx => $m): ?>
        <?php if (!isset($m['role'])) continue; ?>
        <div class="bubble <?= htmlspecialchars($m['role'] ?? 'assistant') ?>" data-index="<?= $idx ?>" data-chat="<?= htmlspecialchars($current_chat) ?>" style="position:relative;">
          <div class="md msg-content" data-raw="<?= htmlspecialchars($m['content'] ?? '', ENT_QUOTES) ?>"></div>
          <?php if (isset($m['files']) && !empty($m['files']) && $m['role'] === 'user'): ?>
            <div class="file-attachments">
              <?php foreach ($m['files'] as $f): ?>
                <div class="file-attachment-item">
                  <span class="file-icon"><?= strpos($f['type'], 'image/') === 0 ? '🖼️' : '📄' ?></span>
                  <span class="file-name-small"><?= htmlspecialchars($f['name']) ?></span>
                  <span class="file-size"><?= round($f['size'] / 1024, 1) ?> KB</span>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if (isset($m['pinned']) && $m['pinned'] === true): ?>
            <span style="position:absolute; top:8px; left:8px; font-size:16px; color:#fbbf24;">📌</span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
    <div id="typing-indicator" class="typing-indicator">
      <span>Amir GPT is typing</span>
      <span class="typing-dots"><span></span><span></span><span></span></span>
    </div>
  </div>

  <?php if ($is_locked_now): ?>
    <div id="lock-message" class="lock-message" style="text-align: center;" data-group="<?= $in_group ? htmlspecialchars($active_group_id) : '' ?>">
      <p style="margin-bottom: 10px;">🔒 برای شروع چت و باز شدن قفل، روی تبلیغ زیر کلیک کنید:</p>
      <?php if (!empty($ad_image)): ?>
        <a href="<?= htmlspecialchars($ad_link) ?>" target="_blank" onclick="unlockAndVisit(event, this.href)">
          <img src="<?= htmlspecialchars($ad_image) ?>" alt="تبلیغ" style="max-width: 100%; max-height: 200px; border-radius: 8px; cursor: pointer; border: 1px solid #444;">
        </a>
        <div class="mt-2">
          <a href="<?= htmlspecialchars($ad_link) ?>" target="_blank" onclick="unlockAndVisit(event, this.href)" class="btn-unlock">ورود به سایت</a>
        </div>
      <?php else: ?>
        <a href="#" onclick="unlockAndVisit(event, '#')" class="btn-unlock">باز کردن قفل</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  


<div class="bottom-bar">
  <div class="container-fluid">
    <div id="message-preview" style="display: none; margin-bottom: 12px; padding: 10px 16px; background: var(--user-msg); border-radius: 15px; max-width: 95%;">
      <div id="preview-files-container" style="display: flex; flex-wrap: wrap; gap: 8px;"></div>
    </div>
    
    <form method="POST" enctype="multipart/form-data" class="chat-form" id="chat-form">
      <input type="hidden" id="knowledge-only-hidden" name="knowledge_only" value="<?= $knowledge_only ? 'on' : 'off' ?>">
      <?php if ($in_group): ?><input type="hidden" name="is_group" value="1"><?php endif; ?>
      <?php if ($user_mode === 'pro'): ?><input type="hidden" name="selected_model" value="<?= htmlspecialchars($saved_model) ?>"><?php endif; ?>
      <div class="d-flex align-items-center" style="gap: 10px;">
        <button class="btn btn-primary d-flex align-items-center justify-content-center" id="send-btn" type="submit" style="border-radius: 50% !important; width: 45px; height: 45px; flex-shrink: 0;" <?= $is_locked_now ? 'disabled' : '' ?>>➤</button>
        <textarea name="msg" id="msg-input" class="form-control input-box" placeholder="پیام شما..." required autocomplete="off" rows="1" style="border-radius: 20px !important; flex-grow: 1; resize: none; max-height: 120px; overflow-y: auto; line-height: 1.4;" <?= $is_locked_now ? 'disabled' : '' ?>></textarea>
        <label class="btn btn-dark border-secondary d-flex align-items-center justify-content-center" style="border-radius: 50% !important; width: 45px; height: 45px; flex-shrink: 0; cursor: pointer;" id="file-upload-label" data-mode="<?= $user_mode ?>">
          📂
          <input type="file" name="file[]" id="file-input" multiple hidden <?= ($user_mode === 'free') ? 'disabled' : '' ?>>
        </label>
      </div>
    </form>
    
    <div class="text-center mt-2" style="font-size: 11px; color: #aaa;">
      ⚠️ امیر جی پی تی ممکن است اشتباه کند.
    </div>
  </div>
</div>

<!-- Modals -->
<!-- مودال نام کاربری / ساخت گروه (چت گروهی) -->
<div class="modal fade" id="groupModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="groupModalTitle">👥 گروه جدید</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <?php if (empty($current_username)): ?>
            <label class="form-label" style="font-size:13px;">نام کاربری شما (برای نمایش در گروه):</label>
            <input type="text" name="username" class="form-control mb-3" placeholder="مثلاً: امیر" maxlength="40" required>
            <input type="hidden" name="set_username" value="1">
          <?php endif; ?>
          <input type="hidden" name="pending_action" id="group-pending-action" value="create_group">
          <input type="hidden" name="group_id" id="group-join-id" value="<?= htmlspecialchars($pending_join ?? '') ?>">
          <div id="group-name-field">
            <label class="form-label" style="font-size:13px;">نام گروه (اختیاری):</label>
            <input type="text" name="group_name" class="form-control" placeholder="نام گروه..." maxlength="60">
          </div>
          <?php if (empty($current_username)): ?>
            <div class="text-muted small mt-2">نام کاربری فقط یک بار پرسیده می‌شود.</div>
          <?php endif; ?>
        </div>
        <div class="modal-footer">
          <?php if (!empty($current_username)): ?>
            <button type="submit" name="create_group" value="1" class="btn btn-info btn-sm w-100">ساخت گروه</button>
          <?php else: ?>
            <button type="submit" class="btn btn-info btn-sm w-100">ادامه</button>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Theme Modal -->
<div class="modal fade" id="themeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">🎨 انتخاب تم</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="d-flex flex-wrap gap-2 justify-content-center">
          <button class="btn btn-sm theme-btn-modal" data-theme="dark" style="background:#0e1117; color:#fff; border:2px solid #444;">🌙 تاریک</button>
          <button class="btn btn-sm theme-btn-modal" data-theme="light" style="background:#f1f5f9; color:#0f172a; border:2px solid #ccc;">☀️ روشن</button>
          <button class="btn btn-sm theme-btn-modal" data-theme="blue" style="background:#0c1a2e; color:#e0f2fe; border:2px solid #3b82f6;">🔵 آبی</button>
          <button class="btn btn-sm theme-btn-modal" data-theme="green" style="background:#0a1f1a; color:#d1fae5; border:2px solid #10b981;">🟢 سبز</button>
          <button class="btn btn-sm theme-btn-modal" data-theme="purple" style="background:#1a0f2e; color:#ede9fe; border:2px solid #8b5cf6;">🟣 بنفش</button>
          <button class="btn btn-sm theme-btn-modal" data-theme="red" style="background:#2e0f0f; color:#fecaca; border:2px solid #ef4444;">🔴 قرمز</button>
        </div>
        <div id="theme-status-modal" class="text-center text-muted small mt-3">تم فعلی: <?= htmlspecialchars($theme) ?></div>
      </div>
    </div>
  </div>
</div>

<!-- Debug Modal -->
<div class="modal fade" id="debugModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-md">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">🛠 دیباگ کد</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <textarea id="code-input-modal" class="form-control" style="background:var(--input-bg); color:var(--text); border:1px solid var(--border); border-radius:8px; min-height:120px; font-family:monospace;" placeholder="کد خود را اینجا وارد کنید..."></textarea>
        <button id="debug-btn-modal" class="btn btn-primary btn-sm w-100 mt-2">🔍 دیباگ کن</button>
        <div id="debug-output-modal" style="display:none; margin-top:10px; background:var(--ai-msg); padding:10px; border-radius:8px; max-height:300px; overflow-y:auto;">
          <pre id="debug-result-code" style="white-space:pre-wrap; margin:0;"></pre>
        </div>
        <button id="debug-copy-btn-modal" class="btn btn-secondary btn-sm w-100 mt-2" style="display:none;">📋 کپی کد اصلاح‌شده</button>
      </div>
    </div>
  </div>
</div>

<!-- Buy Modal -->
<div class="modal fade" id="buyM" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-sm p-3">
    <div class="modal-content bg-dark border-secondary">
      <div class="modal-body text-center p-4">
        <h6>خرید Api امیر جی پی تی</h6>
        <div class="d-grid gap-3 mt-4">
          <a href="https://ble.ir/Mr_cia" target="_blank" class="btn btn-info text-white">بله (Bale)</a>
          <a href="https://t.me/Ciah_am" target="_blank" class="btn btn-primary">تلگرام (Telegram)</a>
        </div>
      </div>
    </div>
  </div>
</div>

<?php if ($user_mode === 'free'): ?>
<div class="modal fade ad-modal" id="adModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-md">
    <div class="modal-content bg-dark text-white border-warning">
      <div class="modal-header border-bottom border-warning">
        <h5 class="modal-title">📢 تبلیغات (جهت حمایت از ما)</h5>
        <!-- امکان بستن با ضربدر فراهم است -->
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body text-center">
        <?php if (!empty($ad_image)): ?>
          <a href="<?= htmlspecialchars($ad_link) ?>" target="_blank" onclick="closeAdModal()">
            <img src="<?= htmlspecialchars($ad_image) ?>" alt="تبلیغ" class="img-fluid rounded" style="cursor: pointer; max-height: 250px;">
          </a>
          <div class="mt-3">
            <a href="<?= htmlspecialchars($ad_link) ?>" target="_blank" onclick="closeAdModal()" class="btn btn-warning btn-ad">🌐 بازدید از سایت</a>
            <button type="button" class="btn btn-secondary btn-ad" data-bs-dismiss="modal">ادامه چت</button>
          </div>
        <?php else: ?>
           <p>تبلیغی برای نمایش وجود ندارد.</p>
           <button type="button" class="btn btn-secondary btn-ad" data-bs-dismiss="modal">ادامه چت</button>
        <?php endif; ?>
        <div class="ad-small-text mt-3">
          <a href="#" data-bs-toggle="modal" data-bs-target="#buyM" data-bs-dismiss="modal">برای حذف تبلیغات Api خریداری کنید</a>
        </div>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="modal fade" id="firstTimeModal" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content bg-dark text-white border-secondary">
      <div class="modal-body text-center p-4">
        <img src="passwordpic.png" class="img-fluid mb-3" alt="Help" style="max-width: 150px;">
        <p>کاربر عزیز، برای حفظ چت‌ها گزینه <strong>Save</strong> را انتخاب کنید.</p>
        <button type="button" class="btn btn-primary w-100" data-bs-dismiss="modal">متوجه شدم</button>
      </div>
    </div>
  </div>
</div>

<!-- Custom Context Menu -->
<div id="customContextMenu" class="custom-context-menu">
  <div class="ctx-item" id="ctx-copy">📋 کپی متن</div>
  <div class="ctx-item" id="ctx-pin">📌 پین/لغو پین</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/highlight.js@11.9.0/lib/common.min.js"></script>

<script>
// ========== Global Variables ==========
let currentSelectedModel = '<?= htmlspecialchars($saved_model) ?>';
let modelList = [];
let isLocked = <?= ($user_mode === 'free' && isset($chats[$current_chat]) && !$chats[$current_chat]['unlocked']) ? 'true' : 'false' ?>;
let currentChatName = '<?= htmlspecialchars($current_chat) ?>';
let contextTarget = null; // for context menu

// ========== Toggle Knowledge Panel ==========
function toggleKnowledgePanel() {
    const content = document.getElementById('knowledgeContent');
    const arrow = document.getElementById('knowledgeArrow');
    content.classList.toggle('collapsed');
    arrow.classList.toggle('collapsed');
}

// اسکریپت مدیریت باز شدن قفل
function unlockAndVisit(e, url) {
    e.preventDefault();
    
    // درخواست به سرور برای باز کردن قفل چت فعلی
    fetch(`?action=unlock_chat&chat=${encodeURIComponent(currentChatName)}`)
        .then(res => res.json())
        .then(data => {
            if(data.success) {
                // مخفی کردن پیام قفل
                const lockMsg = document.getElementById('lock-message');
                if (lockMsg) lockMsg.style.display = 'none';
                
                // فعال کردن دکمه‌ها و فیلد متن
                const msgInput = document.getElementById('msg-input');
                const sendBtn = document.getElementById('send-btn');
                if (msgInput) msgInput.removeAttribute('disabled');
                if (sendBtn) sendBtn.removeAttribute('disabled');
                
                // باز کردن سایت تبلیغ در تب جدید
                if(url && url !== '#') {
                    window.open(url, '_blank');
                }
            }
        }).catch(err => alert('خطا در باز کردن قفل.'));
}

// بستن پنجره تبلیغ در حالت 5 پیامی
function closeAdModal() {
    const myModalEl = document.getElementById('adModal');
    if(myModalEl) {
        const modal = bootstrap.Modal.getInstance(myModalEl) || new bootstrap.Modal(myModalEl);
        modal.hide();
    }
}

// نمایش پاپ‌آپ بعد از هر ۵ پیام
<?php if ($show_ad): ?>
document.addEventListener("DOMContentLoaded", function() {
    const adModalEl = document.getElementById('adModal');
    if(adModalEl) {
        const adModal = new bootstrap.Modal(adModalEl);
        adModal.show();
    }
});
<?php endif; ?>

// ========== تست یک مدل ==========
async function testSingleModel(model) {
    const statusSpan = document.querySelector(`.model-status[data-model="${model}"]`);
    if (!statusSpan) return;
    statusSpan.innerHTML = '⏳';
    statusSpan.style.color = '#fbbf24';
    try {
        const response = await fetch(`?action=test_model&model=${encodeURIComponent(model)}`);
        const data = await response.json();
        if (data.error === 'no_api_key') {
            statusSpan.innerHTML = '⚠️';
            statusSpan.style.color = '#f87171';
            statusSpan.title = 'API Key وارد نشده';
        } else if (data.available) {
            statusSpan.innerHTML = '✅';
            statusSpan.style.color = '#4ade80';
            statusSpan.title = 'مدل فعال است';
        } else {
            statusSpan.innerHTML = '❌';
            statusSpan.style.color = '#f87171';
            statusSpan.title = 'مدل کار نمی‌کند';
        }
    } catch(e) {
        statusSpan.innerHTML = '❌';
        statusSpan.style.color = '#f87171';
        statusSpan.title = 'خطا در تست';
    }
}

// ========== بارگذاری مدل‌ها در منوی کشویی ==========
async function populateModelMenu(refresh = false) {
    const container = document.getElementById('model-list-container');
    if (!container) return;
    container.innerHTML = '<div class="text-muted p-2 text-center">⏳ بارگذاری...</div>';
    try {
        const url = refresh ? '?action=get_models&refresh=1' : '?action=get_models';
        const response = await fetch(url);
        const data = await response.json();
        if (data.error === 'no_api_key') {
            container.innerHTML = '<div class="model-error-message">⚠️ لطفا ابتدا API Key را وارد و ذخیره کنید</div>';
            return;
        }
        if (data.models && data.models.length) {
            modelList = data.models;
            container.innerHTML = '';
            modelList.forEach(model => {
                const div = document.createElement('div');
                div.className = `model-option ${currentSelectedModel === model ? 'active' : ''}`;
                const nameSpan = document.createElement('span');
                nameSpan.className = 'model-name';
                nameSpan.textContent = model;
                nameSpan.onclick = (e) => {
                    e.stopPropagation();
                    selectModel(model);
                };
                const statusSpan = document.createElement('span');
                statusSpan.className = 'model-status';
                statusSpan.setAttribute('data-model', model);
                statusSpan.innerHTML = '❓';
                statusSpan.style.color = '#9ca3af';
                statusSpan.title = 'تست نشده';
                const testBtn = document.createElement('button');
                testBtn.className = 'model-test-btn';
                testBtn.innerHTML = '🔍';
                testBtn.title = 'تست این مدل';
                testBtn.onclick = (e) => {
                    e.stopPropagation();
                    testSingleModel(model);
                };
                div.appendChild(nameSpan);
                div.appendChild(statusSpan);
                div.appendChild(testBtn);
                container.appendChild(div);
            });
        } else {
            container.innerHTML = '<div class="model-error-message">❌ خطا در دریافت مدل‌ها</div>';
        }
    } catch(e) {
        container.innerHTML = '<div class="model-error-message">❌ خطای شبکه</div>';
        console.error(e);
    }
}

function selectModel(model) {
    currentSelectedModel = model;
    document.getElementById('current-model-name').innerText = model;
    document.getElementById('dropdown-selected-model-input').value = model;
    document.querySelectorAll('.model-option').forEach(opt => {
        if (opt.querySelector('.model-name')?.innerText === model) opt.classList.add('active');
        else opt.classList.remove('active');
    });
}

// ========== مدیریت منوی کشویی ==========
document.getElementById('model-menu-btn')?.addEventListener('click', (e) => {
    e.stopPropagation();
    const menu = document.getElementById('model-dropdown-menu');
    if (menu.style.display === 'block') menu.style.display = 'none';
    else {
        populateModelMenu(false);
        menu.style.display = 'block';
    }
});

document.addEventListener('click', function(e) {
    const menu = document.getElementById('model-dropdown-menu');
    const btn = document.getElementById('model-menu-btn');
    if (menu && btn && !btn.contains(e.target) && !menu.contains(e.target)) {
        menu.style.display = 'none';
    }
});

document.getElementById('dropdown-test-model')?.addEventListener('click', () => {
    if (currentSelectedModel) {
        testSingleModel(currentSelectedModel);
    }
});
document.getElementById('dropdown-refresh-models')?.addEventListener('click', () => populateModelMenu(true));

// ========== Knowledge Toggle ==========
document.getElementById('knowledge-only-toggle')?.addEventListener('change', function() {
    const hiddenInput = document.getElementById('knowledge-only-hidden');
    if (hiddenInput) hiddenInput.value = this.checked ? 'on' : 'off';
});

// ========== File Upload Handling ==========
const fileInput = document.getElementById('file-input');
let selectedFiles = new DataTransfer();

document.getElementById('file-upload-label')?.addEventListener('click', function(e) {
    const mode = this.getAttribute('data-mode');
    if (mode === 'free') {
        e.preventDefault();
        e.stopPropagation();
        alert('❌ ارسال فایل در حالت رایگان امکان‌پذیر نیست.\nلطفاً برای استفاده از این قابلیت، API خریداری کنید.');
        return false;
    }
});

fileInput.addEventListener('change', function () {
    if (this.disabled) return;
    for (let i = 0; i < this.files.length; i++) {
        const f = this.files[i];
        let duplicate = false;
        for (const existing of selectedFiles.files) {
            if (existing.name === f.name && existing.size === f.size) { duplicate = true; break; }
        }
        if (!duplicate) selectedFiles.items.add(f);
    }
    this.value = '';
    syncFilesAndPreview();
});

function syncFilesAndPreview() {
    fileInput.files = selectedFiles.files;
    const msgPreview = document.getElementById('message-preview');
    const previewFilesContainer = document.getElementById('preview-files-container');
    previewFilesContainer.innerHTML = '';
    if (selectedFiles.files.length === 0) { 
        msgPreview.style.display = 'none'; 
        return; 
    }
    msgPreview.style.display = 'block';
    Array.from(selectedFiles.files).forEach((file, idx) => {
        const box = document.createElement('div');
        box.style.cssText = 'display: inline-flex; align-items: center; gap: 6px; background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 8px; padding: 4px 8px; font-size: 12px;';
        const icon = file.type.startsWith('image/') ? '🖼️' : '📄';
        const size = (file.size / 1024).toFixed(1);
        box.innerHTML = `
            <span>${icon}</span>
            <span style="max-width: 100px; overflow: hidden; text-overflow: ellipsis;">${escapeHtml(file.name)}</span>
            <span style="font-size: 11px;">${size} KB</span>
            <button type="button" style="background: none; border: none; color: #f87171; cursor: pointer;" data-index="${idx}">✖</button>
        `;
        previewFilesContainer.appendChild(box);
    });
}

document.getElementById('message-preview')?.addEventListener('click', function (e) {
    const btn = e.target.closest('button');
    if (!btn) return;
    const idx = parseInt(btn.getAttribute('data-index'), 10);
    selectedFiles.items.remove(idx);
    syncFilesAndPreview();
});

// ========== Form Submit ==========
document.getElementById('chat-form').addEventListener('submit', function () {
    document.getElementById('typing-indicator').style.display = 'block';
    document.getElementById('send-btn').disabled = true;
    selectedFiles = new DataTransfer();
    document.getElementById('message-preview').style.display = 'none';
    setTimeout(() => window.scrollTo(0, document.body.scrollHeight), 100);
});

// ========== رفتار کلید Enter (موبایل: خط جدید | کامپیوتر: ارسال، Shift+Enter: خط جدید) ==========
(function() {
    const msgInput = document.getElementById('msg-input');
    const chatForm = document.getElementById('chat-form');
    if (!msgInput || !chatForm) return;

    const isMobile = /Mobi|Android|iPhone|iPad|iPod|Windows Phone|IEMobile|BlackBerry/i.test(navigator.userAgent)
        || (navigator.maxTouchPoints > 1 && /Macintosh/.test(navigator.userAgent));

    // تنظیم خودکار ارتفاع کادر متن بر اساس تعداد خطوط
    function autoResize() {
        msgInput.style.height = 'auto';
        msgInput.style.height = Math.min(msgInput.scrollHeight, 120) + 'px';
    }
    msgInput.addEventListener('input', autoResize);
    autoResize();

    msgInput.addEventListener('keydown', function(e) {
        if (e.key !== 'Enter') return;
        // موبایل: اینتر همیشه یک خط پایین می‌آورد
        if (isMobile) return;
        // کامپیوتر: Shift+Enter یک خط پایین، اینتر تنها ارسال می‌کند
        if (e.shiftKey) return;
        e.preventDefault();
        if (msgInput.value.trim() === '') return;
        if (typeof chatForm.requestSubmit === 'function') {
            chatForm.requestSubmit();
        } else {
            chatForm.submit();
        }
    });
})();

// ========== Markdown & Code ==========
marked.setOptions({ gfm: true, breaks: true });

function escapeHtml(str) {
    return String(str).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;').replaceAll("'", '&#039;');
}

function renderAllMessages() {
    const nodes = document.querySelectorAll('.msg-content[data-raw]');
    nodes.forEach(node => {
        const raw = node.getAttribute('data-raw') || '';
        node.innerHTML = marked.parse(raw, { mangle: false, headerIds: false });
        node.querySelectorAll('pre').forEach(pre => {
            if (pre.parentElement.classList.contains('code-wrap')) return;
            const wrap = document.createElement('div'); wrap.className = 'code-wrap';
            const btn = document.createElement('button'); btn.className = 'copy-btn'; btn.textContent = 'کپی کد';
            pre.parentNode.insertBefore(wrap, pre); wrap.appendChild(btn); wrap.appendChild(pre);
            btn.addEventListener('click', async () => {
                await navigator.clipboard.writeText(pre.innerText);
                btn.textContent = 'کپی شد';
                setTimeout(() => (btn.textContent = 'کپی کد'), 1200);
            });
        });
        node.querySelectorAll('pre code').forEach(block => { try { hljs.highlightElement(block); } catch(e) {} });
    });

        // ===== فعال‌سازی MathJax برای فرمول‌های ریاضی =====
    if (window.MathJax && typeof MathJax.typesetPromise === 'function') {
        MathJax.typesetPromise().catch(function(err) {
            console.warn('MathJax error:', err);
        });
    }
}

// ========== اشتراک‌گذاری چت ==========
document.querySelectorAll('.share-chat-btn').forEach(btn => {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        const chatName = this.getAttribute('data-chat');
        if (!chatName) return;
        fetch(`?action=share_chat&chat=${encodeURIComponent(chatName)}`)
            .then(r => r.json())
            .then(data => {
                if (data.success && data.url) {
                    if (navigator.clipboard) {
                        navigator.clipboard.writeText(data.url).then(() => {
                            alert('✅ لینک اشتراک‌گذاری در کلیپ‌بورد کپی شد.\n' + data.url);
                        }).catch(() => {
                            alert('لینک اشتراک‌گذاری:\n' + data.url);
                        });
                    } else {
                        alert('لینک اشتراک‌گذاری:\n' + data.url);
                    }
                } else {
                    alert('❌ خطا در تولید لینک: ' + (data.error || 'نامشخص'));
                }
            })
            .catch(err => alert('❌ خطای شبکه'));
    });
});

// ========== جستجوی پیشرفته در چت‌ها ==========
const searchInput = document.getElementById('search-chat-input');
const searchResults = document.getElementById('search-results');

searchInput.addEventListener('input', function() {
    const q = this.value.trim();
    if (q.length < 2) {
        searchResults.style.display = 'none';
        return;
    }
    fetch(`?action=search_chats&q=${encodeURIComponent(q)}`)
        .then(r => r.json())
        .then(data => {
            const results = data.results || [];
            searchResults.style.display = 'block';
            if (results.length === 0) {
                searchResults.innerHTML = '<div class="text-muted small p-2">نتیجه‌ای یافت نشد.</div>';
                return;
            }
            let html = '';
            results.forEach(item => {
                const roleIcon = item.role === 'user' ? '👤' : '🤖';
                html += `<div class="search-result-item p-1 border-bottom border-secondary" style="font-size: 12px; cursor: pointer;" data-chat="${item.chat}">
                    <span>${roleIcon}</span> <strong>${item.chat}</strong>: 
                    <span style="color: #9ca3af;">${escapeHtml(item.preview)}</span>
                </div>`;
            });
            searchResults.innerHTML = html;
            document.querySelectorAll('.search-result-item').forEach(el => {
                el.addEventListener('click', function() {
                    const chatName = this.getAttribute('data-chat');
                    if (chatName) {
                        const form = document.createElement('form');
                        form.method = 'POST';
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'sel_chat';
                        input.value = chatName;
                        form.appendChild(input);
                        document.body.appendChild(form);
                        form.submit();
                    }
                });
            });
        })
        .catch(err => console.warn('search error', err));
});

// ========== Menu Functions ==========
function toggleMenu() {
    document.getElementById('sidebar').classList.toggle('active');
    document.querySelector('.overlay').classList.toggle('active');
}

function toggleSupportMenu(event) {
    event.stopPropagation();
    document.getElementById('supportDropdown').classList.toggle('show');
}

window.addEventListener('click', function() {
    var dropdown = document.getElementById('supportDropdown');
    if (dropdown?.classList.contains('show')) dropdown.classList.remove('show');
});

// ========== Unlock Chat ==========
async function unlockChat(chatName) {
    try {
        const response = await fetch(`?action=unlock_chat&chat=${encodeURIComponent(chatName)}`);
        const data = await response.json();
        if (data.success) {
            isLocked = false;
            document.getElementById('send-btn').disabled = false;
            document.getElementById('msg-input').disabled = false;
            const fileLabel = document.querySelector('label[for="file-input"]');
            if (fileLabel) {
                fileLabel.style.opacity = '1';
                fileLabel.style.pointerEvents = 'auto';
                document.getElementById('file-input').disabled = false;
            }
            const lockMsg = document.getElementById('lock-message');
            if (lockMsg) lockMsg.style.display = 'none';
        } else {
            alert('خطا در باز کردن قفل. لطفاً دوباره تلاش کنید.');
        }
    } catch(e) {
        alert('خطا در ارتباط با سرور.');
        console.error(e);
    }
}

function unlockGroup(groupId) {
    fetch(`?action=group_unlock&group=${encodeURIComponent(groupId)}`)
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                const sendBtn = document.getElementById('send-btn');
                const msgInput = document.getElementById('msg-input');
                if (sendBtn) sendBtn.disabled = false;
                if (msgInput) msgInput.disabled = false;
                const lockMsg = document.getElementById('lock-message');
                if (lockMsg) lockMsg.style.display = 'none';
            } else {
                alert('خطا در باز کردن قفل گروه.');
            }
        }).catch(() => alert('خطا در ارتباط با سرور.'));
}

function unlockAndVisit(event) {
    event.preventDefault();
    window.open('https://behandish.com', '_blank');
    const lockMsg = document.getElementById('lock-message');
    const groupId = lockMsg ? lockMsg.getAttribute('data-group') : '';
    if (groupId) {
        unlockGroup(groupId);
    } else {
        unlockChat(currentChatName);
    }
}

// ========== رفرش خودکار گروه + حفظ پیش‌نویس (فقط در گروه) ==========
<?php if ($in_group): ?>
(function() {
    const GROUP_ID = <?= json_encode($active_group_id) ?>;
    const DRAFT_KEY = 'amirgpt_group_draft_' + GROUP_ID;
    const input = document.getElementById('msg-input');
    const form = document.getElementById('chat-form');
    let submitting = false; // هنگام ارسال پیام، پیش‌نویس نباید دوباره ذخیره شود

    // بازگردانی پیش‌نویس بعد از رفرش (تا متن در حال تایپ کاربر حذف نشود)
    if (input) {
        try {
            const saved = localStorage.getItem(DRAFT_KEY);
            if (saved && !input.value) input.value = saved;
        } catch (e) {}
        input.addEventListener('input', function() {
            if (submitting) return;
            try { localStorage.setItem(DRAFT_KEY, input.value); } catch (e) {}
        });
    }
    // هنگام ارسال، پیش‌نویس پاک می‌شود و دیگر ذخیره نمی‌شود
    if (form) {
        form.addEventListener('submit', function() {
            submitting = true;
            try { localStorage.removeItem(DRAFT_KEY); } catch (e) {}
        });
    }

    let knownCount = <?= (int)count($active_group['messages']) ?>;
    function pollGroup() {
        if (submitting) return; // در حال ارسال هستیم؛ رفرش/ذخیره پیش‌نویس انجام نشود
        fetch(`?action=group_poll&group=${encodeURIComponent(GROUP_ID)}`)
            .then(r => r.json())
            .then(data => {
                if (submitting) return;
                if (data && data.success && typeof data.count === 'number' && data.count !== knownCount) {
                    // پیام جدیدی از کاربر دیگری آمده است؛ ابتدا پیش‌نویس ذخیره و سپس صفحه رفرش می‌شود
                    knownCount = data.count;
                    if (input && !submitting) {
                        try { localStorage.setItem(DRAFT_KEY, input.value); } catch (e) {}
                    }
                    window.location.reload();
                }
            })
            .catch(() => {});
    }
    setInterval(pollGroup, 3000);

    // بخش دعوت: کپی لینک و اشتراک‌گذاری
    const inviteBox = document.getElementById('group-invite-box');
    if (inviteBox) {
        const inviteUrl = window.location.origin + window.location.pathname + '?join=' + encodeURIComponent(GROUP_ID);
        const linkEl = document.getElementById('group-invite-link');
        if (linkEl) linkEl.textContent = inviteUrl;
        const copyBtn = document.getElementById('group-copy-link-btn');
        const shareBtn = document.getElementById('group-share-link-btn');
        if (copyBtn) copyBtn.addEventListener('click', function() {
            if (navigator.clipboard) {
                navigator.clipboard.writeText(inviteUrl).then(() => {
                    copyBtn.textContent = '✅ کپی شد';
                    setTimeout(() => copyBtn.textContent = '📋 کپی لینک', 1500);
                }).catch(() => prompt('لینک دعوت را کپی کنید:', inviteUrl));
            } else {
                prompt('لینک دعوت را کپی کنید:', inviteUrl);
            }
        });
        if (shareBtn) shareBtn.addEventListener('click', function() {
            if (navigator.share) {
                navigator.share({
                    title: 'دعوت به گروه',
                    text: 'به گروه ما در Amir GPT بپیوندید:',
                    url: inviteUrl
                }).catch(() => {});
            } else if (navigator.clipboard) {
                navigator.clipboard.writeText(inviteUrl).then(() =>
                    alert('مرورگر شما اشتراک‌گذاری مستقیم را پشتیبانی نمی‌کند. لینک کپی شد:\n' + inviteUrl)
                ).catch(() => prompt('لینک دعوت:', inviteUrl));
            } else {
                prompt('لینک دعوت:', inviteUrl);
            }
        });
    }
})();
<?php endif; ?>

// ========== Context Menu (Right-click / Long press) ==========
const ctxMenu = document.getElementById('customContextMenu');
let currentMsgElement = null;

document.addEventListener('contextmenu', function(e) {
    const bubble = e.target.closest('.bubble');
    if (bubble) {
        e.preventDefault();
        currentMsgElement = bubble;
        const x = e.clientX;
        const y = e.clientY;
        ctxMenu.style.display = 'block';
        ctxMenu.style.left = x + 'px';
        ctxMenu.style.top = y + 'px';
    } else {
        ctxMenu.style.display = 'none';
    }
});

let longPressTimer = null;
document.addEventListener('touchstart', function(e) {
    const bubble = e.target.closest('.bubble');
    if (bubble) {
        longPressTimer = setTimeout(() => {
            e.preventDefault();
            currentMsgElement = bubble;
            const touch = e.touches[0];
            ctxMenu.style.display = 'block';
            ctxMenu.style.left = touch.clientX + 'px';
            ctxMenu.style.top = touch.clientY + 'px';
        }, 600);
    }
});
document.addEventListener('touchend', function() { clearTimeout(longPressTimer); });
document.addEventListener('touchmove', function() { clearTimeout(longPressTimer); });

document.addEventListener('click', function(e) {
    if (!ctxMenu.contains(e.target)) {
        ctxMenu.style.display = 'none';
    }
});

document.getElementById('ctx-copy').addEventListener('click', function() {
    if (currentMsgElement) {
        const contentDiv = currentMsgElement.querySelector('.msg-content');
        const raw = contentDiv?.getAttribute('data-raw') || '';
        if (navigator.clipboard) {
            navigator.clipboard.writeText(raw).then(() => {
                alert('✅ متن کپی شد.');
            }).catch(() => alert('کپی نشد.'));
        } else {
            alert('لطفاً دستی کپی کنید:\n' + raw);
        }
        ctxMenu.style.display = 'none';
    }
});

document.getElementById('ctx-pin').addEventListener('click', function() {
    if (currentMsgElement) {
        const group = currentMsgElement.getAttribute('data-group');
        const chat = currentMsgElement.getAttribute('data-chat');
        const index = parseInt(currentMsgElement.getAttribute('data-index'), 10);
        let url = null;
        if (group && !isNaN(index)) {
            url = `?action=group_toggle_pin&group=${encodeURIComponent(group)}&index=${index}`;
        } else if (chat && !isNaN(index)) {
            url = `?action=toggle_pin&chat=${encodeURIComponent(chat)}&index=${index}`;
        }
        if (url) {
            fetch(url)
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        window.location.reload();
                    } else {
                        alert('خطا در تغییر وضعیت پین.');
                    }
                })
                .catch(err => alert('خطای شبکه.'));
        }
        ctxMenu.style.display = 'none';
    }
});

// ========== Pinned Floating Bar ==========
function updatePinnedBar() {
    const bar = document.getElementById('pinned-floating-bar');
    const container = document.getElementById('pinned-items-container');
    const pinnedBubbles = document.querySelectorAll('.bubble');
    const pinnedItems = [];
    pinnedBubbles.forEach(bubble => {
        const pinIndicator = bubble.querySelector('span[style*="position:absolute; top:8px; left:8px;"]');
        if (pinIndicator) {
            const contentDiv = bubble.querySelector('.msg-content');
            const raw = contentDiv?.getAttribute('data-raw') || '';
            const preview = raw.length > 30 ? raw.substring(0, 30) + '...' : raw;
            const chat = bubble.getAttribute('data-chat');
            const group = bubble.getAttribute('data-group');
            const index = parseInt(bubble.getAttribute('data-index'), 10);
            pinnedItems.push({ chat, group, index, preview, element: bubble });
        }
    });
    if (pinnedItems.length === 0) {
        bar.style.display = 'none';
        return;
    }
    bar.style.display = 'flex';
    container.innerHTML = '';
    pinnedItems.forEach(item => {
        const span = document.createElement('span');
        span.className = 'pinned-item';
        span.innerHTML = `
            <span>${escapeHtml(item.preview)}</span>
            <button class="unpin-btn" data-chat="${escapeHtml(item.chat || '')}" data-group="${escapeHtml(item.group || '')}" data-index="${item.index}" title="لغو پین">✖</button>
        `;
        container.appendChild(span);
    });
    container.querySelectorAll('.unpin-btn').forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.stopPropagation();
            const chat = this.getAttribute('data-chat');
            const group = this.getAttribute('data-group');
            const index = parseInt(this.getAttribute('data-index'), 10);
            let url = null;
            if (group && !isNaN(index)) {
                url = `?action=group_toggle_pin&group=${encodeURIComponent(group)}&index=${index}`;
            } else if (chat && !isNaN(index)) {
                url = `?action=toggle_pin&chat=${encodeURIComponent(chat)}&index=${index}`;
            }
            if (url) {
                fetch(url)
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) window.location.reload();
                        else alert('خطا در لغو پین.');
                    })
                    .catch(err => alert('خطای شبکه.'));
            }
        });
    });
}

// ========== Theme Modal ==========
function openThemeModal() {
    const modal = new bootstrap.Modal(document.getElementById('themeModal'));
    modal.show();
}

document.querySelectorAll('.theme-btn-modal').forEach(btn => {
    btn.addEventListener('click', async function() {
        const theme = this.getAttribute('data-theme');
        if (!theme) return;
        document.body.className = 'theme-' + theme;
        document.getElementById('theme-status-modal').innerText = 'تم فعلی: ' + theme;
        try {
            const formData = new FormData();
            formData.append('theme', theme);
            const resp = await fetch('?action=save_theme', { method: 'POST', body: formData });
            const data = await resp.json();
            if (!data.success) console.warn('خطا در ذخیره تم:', data.error);
        } catch(e) { console.warn(e); }
    });
});

// ========== چت گروهی (Group Chat) ==========
(function() {
    const newGroupBtn = document.getElementById('new-group-btn');
    if (newGroupBtn) {
        newGroupBtn.addEventListener('click', function() {
            const hasUsername = this.getAttribute('data-has-username') === '1';
            const pendingInput = document.getElementById('group-pending-action');
            if (pendingInput) pendingInput.value = 'create_group';
            const joinInput = document.getElementById('group-join-id');
            if (joinInput) joinInput.value = '';
            const nameField = document.getElementById('group-name-field');
            if (nameField) nameField.style.display = '';
            const title = document.getElementById('groupModalTitle');
            if (title) title.innerText = '👥 گروه جدید';
            const modal = new bootstrap.Modal(document.getElementById('groupModal'));
            modal.show();
        });
    }

    // کپی لینک دعوت
    document.querySelectorAll('.invite-group-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const gid = this.getAttribute('data-group');
            const url = window.location.origin + window.location.pathname + '?join=' + encodeURIComponent(gid);
            if (navigator.clipboard) {
                navigator.clipboard.writeText(url)
                    .then(() => alert('✅ لینک دعوت کپی شد:\n' + url))
                    .catch(() => prompt('لینک دعوت را کپی کنید:', url));
            } else {
                prompt('لینک دعوت را کپی کنید:', url);
            }
        });
    });

    // نمایش خودکار مودال نام کاربری هنگام ورود با لینک دعوت
    <?php if (!empty($pending_join)): ?>
    window.addEventListener('DOMContentLoaded', function() {
        const pendingInput = document.getElementById('group-pending-action');
        if (pendingInput) pendingInput.value = 'join_group';
        const nameField = document.getElementById('group-name-field');
        if (nameField) nameField.style.display = 'none';
        const title = document.getElementById('groupModalTitle');
        if (title) title.innerText = '👥 پیوستن به گروه';
        const modal = new bootstrap.Modal(document.getElementById('groupModal'));
        modal.show();
    });
    <?php endif; ?>
})();

// ========== Debug Modal ==========
function openDebugModal() {
    const modal = new bootstrap.Modal(document.getElementById('debugModal'));
    modal.show();
}

document.getElementById('debug-btn-modal').addEventListener('click', async function() {
    const code = document.getElementById('code-input-modal').value.trim();
    if (!code) { alert('لطفاً کد را وارد کنید.'); return; }
    const outputDiv = document.getElementById('debug-output-modal');
    const resultPre = document.getElementById('debug-result-code');
    const copyBtn = document.getElementById('debug-copy-btn-modal');
    outputDiv.style.display = 'block';
    resultPre.textContent = '⏳ در حال دیباگ...';
    copyBtn.style.display = 'none';
    try {
        const formData = new FormData();
        formData.append('code', code);
        const resp = await fetch('?action=debug_code', { method: 'POST', body: formData });
        const data = await resp.json();
        if (data.error) {
            resultPre.textContent = '❌ ' + data.error;
        } else if (data.output) {
            resultPre.textContent = data.output;
            copyBtn.style.display = 'block';
            copyBtn.onclick = function() {
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(data.output).then(() => {
                        copyBtn.textContent = '✅ کپی شد';
                        setTimeout(() => { copyBtn.textContent = '📋 کپی کد اصلاح‌شده'; }, 1500);
                    }).catch(() => alert('کپی نشد.'));
                } else {
                    alert('لطفاً دستی کپی کنید:\n' + data.output);
                }
            };
        } else {
            resultPre.textContent = '❌ پاسخ نامعتبر.';
        }
    } catch(err) {
        resultPre.textContent = '❌ خطای شبکه: ' + err.message;
    }
});

// ========== بارگذاری اولیه ==========
window.addEventListener('load', function () {
    if (!localStorage.getItem('first_visit_shown')) {
        new bootstrap.Modal(document.getElementById('firstTimeModal')).show();
        localStorage.setItem('first_visit_shown', 'true');
    }
    loadBalance();
    setInterval(loadBalance, 30000);
    updatePinnedBar();
});

function loadBalance() {
    fetch('?action=get_balance')
        .then(r => r.json())
        .then(d => {
            if (d.balance) document.getElementById('balance-display').innerText = d.balance;
        })
        .catch(e => console.warn('balance error', e));
}

renderAllMessages();
window.scrollTo(0, document.body.scrollHeight);
</script>
</body>
</html>
