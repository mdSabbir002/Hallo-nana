<?php

/**
 * Premium Telegram Proxy Seller Bot Script - Bot API 8.0+ Ready
 * Language: PHP (Single File, Production-Ready)
 * Database: SQLite (Self-initialized, optimized connection handles)
 */

// --- PERFORMANCE & BUG FIX OVERRIDES ---
set_time_limit(0); 
ignore_user_abort(true);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

// --- CONFIGURATION ---
define('BOT_TOKEN', '8805631580:AAHgaMvJYyYUakDqDq1RQFXFHayOE_U6--Y'); 
define('MASTER_ADMIN_ID', 7247608671);     
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');

// --- DATABASE SETUP (SQLite) ---
try {
    $db = new PDO('sqlite:proxy_store.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    
    $db->exec("PRAGMA busy_timeout = 5000;");

    // Initialize Schema
    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY,
        username TEXT,
        balance REAL DEFAULT 0.0,
        state TEXT DEFAULT 'idle',
        state_data TEXT,
        role TEXT DEFAULT 'user',
        lang TEXT DEFAULT 'en',
        status TEXT DEFAULT 'active'
    )");

    try {
        $db->exec("ALTER TABLE users ADD COLUMN lang TEXT DEFAULT 'en'");
    } catch (Exception $e) {}

    try {
        $db->exec("ALTER TABLE users ADD COLUMN status TEXT DEFAULT 'active'");
    } catch (Exception $e) {}

    $db->exec("CREATE TABLE IF NOT EXISTS services (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT UNIQUE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS packages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        service_id INTEGER,
        name TEXT,
        price REAL,
        FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS stock (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        package_id INTEGER,
        proxy_data TEXT,
        status TEXT DEFAULT 'available',
        user_id INTEGER DEFAULT NULL,
        proxy_checker_link TEXT DEFAULT NULL,
        FOREIGN KEY (package_id) REFERENCES packages(id) ON DELETE CASCADE
    )");

    try {
        $db->exec("ALTER TABLE stock ADD COLUMN proxy_checker_link TEXT DEFAULT NULL");
    } catch (Exception $e) {}

    // MB Checker Table for independent admin panel management
    $db->exec("CREATE TABLE IF NOT EXISTS mb_checker_packages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT,
        url TEXT
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS deposits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER,
        method TEXT,
        amount REAL,
        trx_id TEXT UNIQUE,
        status TEXT DEFAULT 'pending'
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS system_config (
        setting_key TEXT PRIMARY KEY,
        setting_value TEXT
    )");

    $stmt = $db->prepare("INSERT OR IGNORE INTO users (id, username, role, lang, status) VALUES (?, ?, 'admin', 'en', 'active')");
    $stmt->execute([MASTER_ADMIN_ID, 'MasterAdmin']);
    
    $stmtUpdateRole = $db->prepare("UPDATE users SET role = 'admin' WHERE id = ?");
    $stmtUpdateRole->execute([MASTER_ADMIN_ID]);

} catch (PDOException $e) {
    error_log("Database initialization failed: " . $e->getMessage());
    http_response_code(200); 
    exit("Database Connection Error.");
}

// --- TELEGRAM HELPER FUNCTIONS ---
function makeRequest($method, $data = []) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, API_URL . $method);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res, true);
}

// --- REST OF HELPERS AND DATA HANDLERS ---
function sendMessage($chat_id, $text, $keyboard = null, $parse_mode = 'HTML', $reply_to_message_id = null) {
    $data = ['chat_id' => $chat_id, 'text' => $text, 'parse_mode' => $parse_mode];
    if ($keyboard) {
        $data['reply_markup'] = json_encode($keyboard);
    }
    if ($reply_to_message_id) {
        $data['reply_to_message_id'] = $reply_to_message_id;
    }
    return makeRequest('sendMessage', $data);
}

function editMessage($chat_id, $message_id, $text, $keyboard = null, $parse_mode = 'HTML') {
    $data = ['chat_id' => $chat_id, 'message_id' => $message_id, 'text' => $text, 'parse_mode' => $parse_mode];
    if ($keyboard) {
        $data['reply_markup'] = json_encode($keyboard);
    }
    return makeRequest('editMessageText', $data);
}

function answerCallback($callback_query_id, $text, $show_alert = false) {
    return makeRequest('answerCallbackQuery', [
        'callback_query_id' => $callback_query_id,
        'text' => $text,
        'show_alert' => $show_alert
    ]);
}

function checkChannelMembership($user_id, $channel_id) {
    if (empty($channel_id)) return true;
    $res = makeRequest('getChatMember', ['chat_id' => $channel_id, 'user_id' => $user_id]);
    if (isset($res['ok']) && $res['ok'] && isset($res['result']['status'])) {
        $status = $res['result']['status'];
        return in_array($status, ['creator', 'administrator', 'member']);
    }
    return false;
}

function getUser($chat_id, $username = 'N/A') {
    global $db;
    try {
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$chat_id]);
        $user = $stmt->fetch();
        if (!$user) {
            $role = ((int)$chat_id === MASTER_ADMIN_ID) ? 'admin' : 'user';
            $stmt = $db->prepare("INSERT OR IGNORE INTO users (id, username, role, lang, status) VALUES (?, ?, ?, 'en', 'active')");
            $stmt->execute([$chat_id, $username, $role]);
            return ['id' => $chat_id, 'username' => $username, 'balance' => 0.0, 'state' => 'idle', 'state_data' => '', 'role' => $role, 'lang' => 'en', 'status' => 'active'];
        }
        if (empty($user['lang'])) {
            $user['lang'] = 'en';
        }
        if (empty($user['status'])) {
            $user['status'] = 'active';
        }
        return $user;
    } catch (Exception $e) {
        return ['id' => $chat_id, 'username' => $username, 'balance' => 0.0, 'state' => 'idle', 'state_data' => '', 'role' => 'user', 'lang' => 'en', 'status' => 'active'];
    }
}

function updateUserState($chat_id, $state, $data = null) {
    global $db;
    try {
        $jsonData = $data ? json_encode($data) : null;
        $stmt = $db->prepare("UPDATE users SET state = ?, state_data = ? WHERE id = ?");
        $stmt->execute([$state, $jsonData, $chat_id]);
    } catch (Exception $e) {
        error_log("Failed to save user state configuration: " . $e->getMessage());
    }
}

function updateUserLang($chat_id, $lang) {
    global $db;
    try {
        $stmt = $db->prepare("UPDATE users SET lang = ? WHERE id = ?");
        $stmt->execute([$lang, $chat_id]);
    } catch (Exception $e) {
        error_log("Failed to update user language: " . $e->getMessage());
    }
}

function isAdmin($user) {
    if (!isset($user['id'])) return false;
    return ($user['role'] === 'admin' || (int)$user['id'] === MASTER_ADMIN_ID);
}

function getSystemSetting($key) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT setting_value FROM system_config WHERE setting_key = ?");
        $stmt->execute([$key]);
        return $stmt->fetchColumn() ?: '';
    } catch (Exception $e) {
        return '';
    }
}

function getMinDepositForMethod($method) {
    $specific = getSystemSetting('min_deposit_' . $method);
    if ($specific !== '') return $specific;
    return getSystemSetting('min_deposit_amount') ?: '20';
}

function getTextString($key, $lang = 'en', $method = 'bKash') {
    $min_dep = getMinDepositForMethod($method);
    $unit = (strcasecmp($method, 'Binance') === 0) ? 'USD' : 'TK';
    
    $strings = [
        'en' => [
            'action_cancelled' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> <b>Action Cancelled!</b>",
            'access_denied' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> <b>Access Denied!</b>\n\nYou must join our updates channel to use the bot services. Click the button below to join, then verify your subscription.",
            'not_joined' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> You have not joined the channel yet!",
            'thank_you_sub' => "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> Thank you for subscribing!",
            'welcome_msg' => "<tg-emoji emoji-id=\"5461117441612462242\">🙂</tg-emoji> <b>Welcome to the Premium Proxy Store!</b>\n\nExplore high-speed and ultra-secure proxy lines.",
            'welcome_start' => "<tg-emoji emoji-id=\"5461117441612462242\">🙂</tg-emoji> <b>Welcome to the Premium Proxy Store Bot Engine!</b>\n\nAcquire ultra-high-speed proxy routing allocations effortlessly. Use the keyboard options below to proceed.",
            'msg_transmitted' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Message transmitted to user successfully.",
            'msg_from_admin' => "<tg-emoji emoji-id=\"5443038326535759644\">💬</tg-emoji> <b>Message from Admin:</b>\n\n",
            'no_pkg_found' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> No packages found under this service line!",
            'select_pkg' => "<tg-emoji emoji-id=\"5231200819986047254\">📊</tg-emoji> <b>Select Your Preferred Package:</b>",
            'select_srv' => "<tg-emoji emoji-id=\"5229064374403998351\">🛍</tg-emoji> <b>Select a Premium Service Line:</b>",
            'stock_out' => "<tg-emoji emoji-id=\"5210952531676504517\">❗️</tg-emoji> Sorry, this specific package tier is currently out of stock!",
            'pkg_mismatch' => "Package entry data mismatch record link.",
            'runtime_stock_out' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> Sorry, item went out of stock right at processing runtime!",
            'insufficient_funds' => "<tg-emoji emoji-id=\"5210952531676504517\">🚫</tg-emoji> Insufficient funds! Please top up your wallet balance first.",
            'purchase_success_cb' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Purchase Completed Successfully!",
            'purchase_success_msg' => "<tg-emoji emoji-id=\"5251203410396458957\">🛡</tg-emoji> <b>𝗣𝗨𝗥𝗖𝗛𝗔𝗦𝗘 𝗦𝗨𝗖𝗖𝗘𝗦𝗦𝗙𝗨𝗟</b>\n━━━━━━━━━━━━━━━━━━━━━━━━━\n<tg-emoji emoji-id=\"5427168083074628963\">💎</tg-emoji> <b>Package Name :</b> {pkg_name}\n<tg-emoji emoji-id=\"5282843764451195532\">🖥</tg-emoji> <b>Order Number :</b> #{order_id}\n<tg-emoji emoji-id=\"5231012545799666522\">🔍</tg-emoji> <b>Service Line :</b> {service_type}\n<tg-emoji emoji-id=\"5447410659077661506\">🗓</tg-emoji> <b>Time & Date :</b> {process_time}\n━━━━━━━━━━━━━━━━━━━━━━━━━\n<tg-emoji emoji-id=\"5296369303661067030\">🔒</tg-emoji> <b>𝗣𝗥𝗢𝗫𝗬 𝗗𝗘𝗧𝗔𝗜𝗟𝗦:</b>\n\n{proxy_data}\n━━━━━━━━━━━━━━━━━━━━━━━━━\n<tg-emoji emoji-id=\"5341498088408234504\">💯</tg-emoji> <b>Thank you for using our premium network service!</b>",
            'tx_fault' => "System transactional loop breakdown fault error logic.",
            'enter_dep_amount' => "<tg-emoji emoji-id=\"5409048419211682843\">💵</tg-emoji> <b>Enter Deposit Amount:</b>\n\n<u>Note:</u> Minimum deposit threshold limit is " . $min_dep . " " . $unit . ".",
            'select_gateway' => "<tg-emoji emoji-id=\"5233326571099534068\">💸</tg-emoji> <b>Select Gateway Channel Option:</b>",
            'support_ticket' => "PLACEHOLDER_SUPPORT",
            'dep_threshold_err' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Minimum acceptable level is " . $min_dep . " " . $unit . ". Retype input:",
            'dep_instructions' => "PLACEHOLDER_INSTRUCTIONS",
            'dep_logged_user' => "<tg-emoji emoji-id=\"5386367538735104399\">⏳</tg-emoji> <b>Deposit Request Successfully Received!</b>\n\nYour transaction data has been forwarded for manual auditing. It will be approved after admin review.",
            'dep_collision_err' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Collision error footprint: This Transaction ID has already been recorded inside database index charts before.",
            'support_dispatched' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Support inquiry data packages securely dispatched downstream.",
            'user_dashboard' => "<tg-emoji emoji-id=\"5231005931550030290\">💸</tg-emoji> <b>User Account Dashboard:</b>\n\n• <b>User ID:</b> <code>{chat_id}</code>\n• <b>Username Profile:</b> @{username}\n• <b>Current Wallet Balance:</b> {balance}",
            'fallback_err' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> Command syntax structural pattern mapping exception query error. Use /start to return home.",
            'lang_select_msg' => "<tg-emoji emoji-id=\"5447410659077661506\">🌐</tg-emoji> <b>Select Your Preferred Language:</b>",
            'lang_changed_success' => "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> Language successfully updated to English!",
            'dep_approved_user' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> <b>Deposit Approved!</b>\n\nA sum of <code>{amount} TK</code> was pushed successfully to your store account balance.",
            'dep_rejected_user' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> <b>Deposit Rejected!</b>\n\nYour recent top-up request has been declined. Cross-check parameters or reach out to live support channels."
        ],
        'bn' => [
            'action_cancelled' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> <b>কার্যক্রমটি বাতিল করা হয়েছে!</b>",
            'access_denied' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> <b>প্রবেশাধিকার অস্বীকৃত!</b>\n\nবটের সুবিধাসমূহ ব্যবহার করতে আপনাকে অবশ্যই আমাদের আপডেট চ্যানেলে যুক্ত হতে হবে। নিচের বাটনে ক্লিক করে যুক্ত হোন, তারপর সাবক্রিপশন যাচাই করুন।",
            'not_joined' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> আপনি এখনও চ্যানেলে যুক্ত হননি!",
            'thank_you_sub' => "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> সাবক্রাইব করার জন্য আপনাকে ধন্যবাদ!",
            'welcome_msg' => "<tg-emoji emoji-id=\"5461117441612462242\">🙂</tg-emoji> <b>প্রিমিয়াম প্রক্সি স্টোরে আপনাকে স্বাগতম!</b>\n\nউচ্চ গতিসম্পন্ন এবং অত্যন্ত সুরক্ষিত প্রক্সি লাইনগুলো এক্সপ্লোর করুন।",
            'welcome_start' => "<tg-emoji emoji-id=\"5461117441612462242\">🙂</tg-emoji> <b>প্রিমিয়াম প্রক্সি স্টোর বটে আপনাকে স্বাগতম!</b>\n\nঅনায়াসে অতি-উচ্চ গতির প্রক্সি রুট সংগ্রহ করুন। সামনে এগিয়ে যেতে নিচের অপশনগুলো ব্যবহার করুন।",
            'msg_transmitted' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> <b>বার্তাটি সফলভাবে ইউজারের কাছে পাঠানো হয়েছে।</b>",
            'msg_from_admin' => "<tg-emoji emoji-id=\"5443038326535759644\">💬</tg-emoji> <b>অ্যাডমিন থেকে বার্তা:</b>\n\n",
            'no_pkg_found' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> এই সার্ভিস লাইনের অধীনে কোনো প্যাকেজ পাওয়া যায়নি!",
            'select_pkg' => "<tg-emoji emoji-id=\"5231200819986047254\">📊</tg-emoji> <b>আপনার পছন্দের প্যাকেজটি নির্বাচন করুন:</b>",
            'select_srv' => "<tg-emoji emoji-id=\"5229064374403998351\">🛍</tg-emoji> <b>একটি প্রিমিয়াম সার্ভিস লাইন নির্বাচন করুন:</b>",
            'stock_out' => "<tg-emoji emoji-id=\"5210952531676504517\">❗️</tg-emoji> দুঃখিত, এই নির্দিষ্ট প্যাকেজটি বর্তমানে স্টক আউট!",
            'pkg_mismatch' => "প্যাকেজ এন্ট্রি ডাটা রেকর্ডের সাথে মিলছে না।",
            'runtime_stock_out' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> দুঃখিত, প্রসেসিং চলাকালীন সময়েই আইটেমটি স্টক আউট হয়ে গেছে!",
            'insufficient_funds' => "<tg-emoji emoji-id=\"5210952531676504517\">🚫</tg-emoji> পর্যাপ্ত ব্যালেন্স নেই! অনুগ্রহ করে আগে আপনার ওয়ালেট টপ-আপ করুন।",
            'purchase_success_cb' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> ক্রয় সফলভাবে সম্পন্ন হয়েছে!",
            'purchase_success_msg' => "<tg-emoji emoji-id=\"5251203410396458957\">🛡</tg-emoji> <b>𝗣𝗨𝗥𝗖𝗛𝗔𝗦𝗘 𝗦𝗨𝗖𝗖𝗘𝗦𝗦𝗙𝗨𝗟</b>\n━━━━━━━━━━━━━━━━━━━━━━━━━\n<tg-emoji emoji-id=\"5427168083074628963\">💎</tg-emoji> <b>প্যাকেজের নাম :</b> {pkg_name}\n<tg-emoji emoji-id=\"5282843764451195532\">🖥</tg-emoji> <b>অর্ডার নাম্বার :</b> #{order_id}\n<tg-emoji emoji-id=\"5231012545799666522\">🔍</tg-emoji> <b>সার্ভিস লাইন :</b> {service_type}\n<tg-emoji emoji-id=\"5447410659077661506\">🗓</tg-emoji> <b>সময় ও তারিখ :</b> {process_time}\n━━━━━━━━━━━━━━━━━━━━━━━━━\n<tg-emoji emoji-id=\"5296369303661067030\">🔒</tg-emoji> <b>𝗣𝗥𝗢𝗫𝗬 𝗗𝗘𝗧𝗔𝗜𝗟𝗦:</b>\n\n{proxy_data}\n━━━━━━━━━━━━━━━━━━━━━━━━━\n<tg-emoji emoji-id=\"5341498088408234504\">💯</tg-emoji> <b>আমাদের প্রিমিয়াম নেটওয়ার্ক সার্ভিসটি ব্যবহার করার জন্য আপনাকে ধন্যবাদ!</b>",
            'tx_fault' => "সিস্টেম ট্রানজেকশনাল লুপে ত্রুটি দেখা দিয়েছেন।",
            'enter_dep_amount' => "<tg-emoji emoji-id=\"5409048419211682843\">💵</tg-emoji> <b>ডিপোজিট পরিমাণ লিখুন:</b>\n\n<u>নোট:</u> সর্বনিম্ন ডিপোজিট সীমা " . $min_dep . " " . $unit . "।",
            'select_gateway' => "<tg-emoji emoji-id=\"5233326571099534068\">💸</tg-emoji> <b>পেমেন্ট গেটওয়ে অপশন নির্বাচন করুন:</b>",
            'support_ticket' => "PLACEHOLDER_SUPPORT",
            'dep_threshold_err' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> সর্বনিম্ন গ্রহণযোগ্য পরিমাণ " . $min_dep . " " . $unit . "। পুনরায় টাইপ করুন:",
            'dep_instructions' => "PLACEHOLDER_INSTRUCTIONS",
            'dep_logged_user' => "<tg-emoji emoji-id=\"5386367538735104399\">⏳</tg-emoji> <b>ডিপোজিট রিকোয়েস্টটি সফলভাবে গ্রহণ করা হয়েছে!</b>\n\nRisk assessment engine logic check.\n\nআপনার ট্রানজেকশন ডাটাটি ম্যানুয়াল অডিটের জন্য পাঠানো হয়েছে। অ্যাডমিন রিভিউ করার পর এটি অ্যাপ্রুভ করা হবে।",
            'dep_collision_err' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> ট্রানজেকশন আইডি ত্রুটি: এই ট্রানজেকশন আইডিটি ইতিমধ্যে ডাটাবেজে রেকর্ড করা হয়েছে।",
            'support_dispatched' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> সাপোর্ট ইনকোয়ারি ডাটাパッケージটি সফলভাবে পাঠানো হয়েছে।",
            'no_srv_available' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> এই মুহূর্তে সিস্টেমে কোনো সার্ভিস উপলব্ধি নেই।",
            'user_dashboard' => "<tg-emoji emoji-id=\"5231005931550030290\">💸</tg-emoji> <b>ইউজার অ্যাকাউন্ট ড্যাশবোর্ড:</b>\n\n• <b>ইউজার আইডি:</b> <code>{chat_id}</code>\n• <b>ইউজারনেম প্রোফাইল:</b> @{username}\n• <b>বর্তমান ওয়ালেট ব্যালেন্স:</b> {balance}",
            'fallback_err' => "<tg-emoji emoji-id=\"5447644880824181073\">⚠️</tg-emoji> কমান্ড সিনট্যাক্স কাঠামোগত ত্রুটি। হোম মেনুতে ফিরে যেতে /start ব্যবহার করুন।",
            'lang_select_msg' => "<tg-emoji emoji-id=\"5447410659077661506\">🌐</tg-emoji> <b>আপনার পছন্দের ভাষাটি নির্বাচন করুন / Select Your Preferred Language:</b>",
            'lang_changed_success' => "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> ভাষা সফলভাবে বাংলায় পরিবর্তন করা হয়েছে!",
            'dep_approved_user' => "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> <b>ডিপোজিট অনুমোদিত হয়েছে!</b>\n\nমোট <code>{amount} TK</code> সফলভাবে আপনার স্টোর অ্যাকাউন্ট ব্যালেন্সে যোগ করা হয়েছে।",
            'dep_rejected_user' => "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> <b>ডিপোজিট প্রত্যাখ্যাত হয়েছে!</b>\n\nYour recent top-up request has been declined. Cross-check parameters or reach out to live support channels."
        ]
    ];
    return $strings[$lang][$key] ?? ($strings['en'][$key] ?? '');
}

function getMainMenu() {
    return [
        'keyboard' => [
            [
                ['text' => 'My Balance', 'icon_custom_emoji_id' => '5409048419211682843'], 
                ['text' => 'Buy Proxy', 'icon_custom_emoji_id' => '5229064374403998351'] 
            ],
            [
                ['text' => 'Deposit', 'icon_custom_emoji_id' => '5233326571099534068'],    
                ['text' => 'Support', 'icon_custom_emoji_id' => '5443038326535759644']    
            ],
            [
                ['text' => 'Language', 'icon_custom_emoji_id' => '5447410659077661506'],
                ['text' => 'MB CHECKER', 'icon_custom_emoji_id' => '5251203410396458957']
            ]
        ],
        'resize_keyboard' => true
    ];
}

function getCancelKeyboard() {
    return [
        'keyboard' => [
            [['text' => 'Cancel', 'icon_custom_emoji_id' => '5210952531676504517']] 
        ],
        'resize_keyboard' => true
    ];
}

function getLanguageInlineKeyboard() {
    return [
        'inline_keyboard' => [
            [
                ['text' => 'Bangla', 'callback_data' => 'set_lang_bn', 'icon_custom_emoji_id' => '5911365056594973179'],
                ['text' => 'English', 'callback_data' => 'set_lang_en', 'icon_custom_emoji_id' => '5913443365499703513']
            ]
        ]
    ];
}

// --- MAIN WEBHOOK PROCESSING ---
$update = json_decode(file_get_contents('php://input'), true);
if (!$update) {
    http_response_code(200);
    exit;
}

$chat_id = null;
$text = null;
$message_id = null;
$username = 'N/A';
$is_callback = false;
$callback_id = null;

if (isset($update['message'])) {
    $chat_id = $update['message']['chat']['id'] ?? null;
    $text = trim($update['message']['text'] ?? '');
    $message_id = $update['message']['message_id'] ?? null;
    $username = $update['message']['from']['username'] ?? 'N/A';
} elseif (isset($update['callback_query'])) {
    $is_callback = true;
    $callback_id = $update['callback_query']['id'] ?? null;
    $chat_id = $update['callback_query']['message']['chat']['id'] ?? null;
    $text = trim($update['callback_query']['data'] ?? '');
    $message_id = $update['callback_query']['message']['message_id'] ?? null;
    $username = $update['callback_query']['from']['username'] ?? 'N/A';
}

if (!$chat_id) {
    http_response_code(200);
    exit;
}

$user = getUser($chat_id, $username);

// --- BAN SYSTEM MIDDLEWARE ---
if (isset($user['status']) && $user['status'] === 'banned') {
    sendMessage($chat_id, "❌ <b>You are banned from using this bot!</b>");
    http_response_code(200);
    exit;
}

$u_lang = $user['lang'] ?? 'en';
$state_data = !empty($user['state_data']) ? json_decode($user['state_data'], true) : [];
$is_user_admin = isAdmin($user);

if ($text === 'Cancel' || $text === '❌ Cancel') {
    updateUserState($chat_id, 'idle');
    sendMessage($chat_id, getTextString('action_cancelled', $u_lang), getMainMenu());
    http_response_code(200);
    exit;
}

// --- FORCE CHANNEL JOIN CHECK MIDDLEWARE ---
$force_join_status = getSystemSetting('force_channel_status'); 
if (!$is_user_admin && $force_join_status === 'enabled') {
    $target_channel = getSystemSetting('force_channel_id');
    if (!empty($target_channel)) {
        $is_member = checkChannelMembership($chat_id, $target_channel);
        if (!$is_member) {
            $invite_link = getSystemSetting('force_channel_link') ?: 'https://t.me/';
            $msg = getTextString('access_denied', $u_lang);
            $kb = [
                'inline_keyboard' => [
                    [['text' => 'Join Channel', 'url' => $invite_link, 'icon_custom_emoji_id' => '5424818078833715060']],
                    [['text' => 'Check Subscription', 'callback_data' => 'check_sub_status', 'icon_custom_emoji_id' => '5206607081334906820']]
                ]
            ];
            if ($is_callback && $text === 'check_sub_status') {
                answerCallback($callback_id, getTextString('not_joined', $u_lang), true);
                http_response_code(200);
                exit;
            }
            if ($is_callback) {
                editMessage($chat_id, $message_id, $msg, $kb);
            } else {
                sendMessage($chat_id, $msg, $kb);
            }
            http_response_code(200);
            exit;
        }
    }
}

if ($is_callback && $text === 'check_sub_status') {
    answerCallback($callback_id, getTextString('thank_you_sub', $u_lang));
    sendMessage($chat_id, getTextString('welcome_msg', $u_lang), getMainMenu());
    http_response_code(200);
    exit;
}

// --- ADMIN LIVE CHAT ROUTING VIA REPLY ---
if (isset($update['message']['reply_to_message']) && $is_user_admin && !empty($text)) {
    $reply_text = $update['message']['reply_to_message']['text'] ?? '';
    if (preg_match('/🔍 User ID:\s*([0-9]+)/u', $reply_text, $matches)) {
        $target_user_id = $matches[1];
        $target_user = getUser($target_user_id);
        $t_lang = $target_user['lang'] ?? 'en';
        sendMessage($target_user_id, getTextString('msg_from_admin', $t_lang) . htmlspecialchars($text));
        sendMessage($chat_id, getTextString('msg_transmitted', $u_lang));
        http_response_code(200);
        exit;
    }
}

// --- HANDLE CALLBACKS ---
if ($is_callback) {

    if ($text === 'cancel_action') {
        updateUserState($chat_id, 'idle');
        editMessage($chat_id, $message_id, getTextString('action_cancelled', $u_lang), null);
        http_response_code(200);
        exit;
    }

    if ($text === 'set_lang_bn' || $text === 'set_lang_en') {
        $selected_lang = ($text === 'set_lang_bn') ? 'bn' : 'en';
        updateUserLang($chat_id, $selected_lang);
        answerCallback($callback_id, getTextString('lang_changed_success', $selected_lang));
        editMessage($chat_id, $message_id, getTextString('lang_changed_success', $selected_lang), null);
        sendMessage($chat_id, getTextString('welcome_msg', $selected_lang), getMainMenu());
        http_response_code(200);
        exit;
    }

    if (strpos($text, 'buy_srv_') === 0) {
        $service_id = (int)str_replace('buy_srv_', '', $text);
        $stmt = $db->prepare("SELECT * FROM packages WHERE service_id = ?");
        $stmt->execute([$service_id]);
        $packages = $stmt->fetchAll();
        if (empty($packages)) {
            answerCallback($callback_id, getTextString('no_pkg_found', $u_lang), true);
            http_response_code(200);
            exit;
        }
        $buttons = [];
        $rate = floatval(getSystemSetting('binance_conversion_rate') ?: '128');
        foreach ($packages as $pkg) {
            $sCheck = $db->prepare("SELECT COUNT(*) FROM stock WHERE package_id = ? AND status = 'available'");
            $sCheck->execute([$pkg['id']]);
            $count = $sCheck->fetchColumn();
            if ($count > 0) {
                $pkg_usd = ($rate > 0) ? round($pkg['price'] / $rate, 2) : 0;
                $buttons[] = [['text' => $pkg['name'] . " — " . $pkg['price'] . " TK (" . $pkg_usd . " USD)", 'callback_data' => "buy_pkg_" . $pkg['id'], 'icon_custom_emoji_id' => '5474667187258006816']];
            } else {
                $buttons[] = [['text' => $pkg['name'] . " [STOCK OUT]", 'callback_data' => "stock_out_alert", 'icon_custom_emoji_id' => '5210952531676504517']];
            }
        }
        $buttons[] = [['text' => ($u_lang === 'bn' ? 'সার্ভিসে ফিরে যান' : 'Back to Services'), 'callback_data' => 'back_to_services', 'icon_custom_emoji_id' => '5438317325541448375']];
        editMessage($chat_id, $message_id, getTextString('select_pkg', $u_lang), ['inline_keyboard' => $buttons]);
        http_response_code(200);
        exit;
    }

    if ($text === 'back_to_services') {
        $stmt = $db->query("SELECT * FROM services");
        $services = $stmt->fetchAll();
        $buttons = [];
        foreach ($services as $srv) {
            $buttons[] = [['text' => $srv['name'], 'callback_data' => "buy_srv_" . $srv['id'], 'icon_custom_emoji_id' => '5229064374403998351']];
        }
        editMessage($chat_id, $message_id, getTextString('select_srv', $u_lang), ['inline_keyboard' => $buttons]);
        http_response_code(200);
        exit;
    }

    if ($text === 'stock_out_alert') {
        answerCallback($callback_id, getTextString('stock_out', $u_lang), true);
        http_response_code(200);
        exit;
    }

    if (strpos($text, 'buy_pkg_') === 0) {
        $package_id = (int)str_replace('buy_pkg_', '', $text);
        $stmt = $db->prepare("SELECT * FROM packages WHERE id = ?");
        $stmt->execute([$package_id]);
        $pkg = $stmt->fetch();
        if (!$pkg) {
            answerCallback($callback_id, getTextString('pkg_mismatch', $u_lang), true);
            http_response_code(200);
            exit;
        }
        $stmt = $db->prepare("SELECT * FROM stock WHERE package_id = ? AND status = 'available' LIMIT 1");
        $stmt->execute([$package_id]);
        $stockItem = $stmt->fetch();
        if (!$stockItem) {
            answerCallback($callback_id, getTextString('runtime_stock_out', $u_lang), true);
            http_response_code(200);
            exit;
        }
        $uCheck = $db->prepare("SELECT balance FROM users WHERE id = ?");
        $uCheck->execute([$chat_id]);
        $current_balance = $uCheck->fetchColumn();
        if ($current_balance < $pkg['price']) {
            answerCallback($callback_id, getTextString('insufficient_funds', $u_lang), true);
            http_response_code(200);
            exit;
        }

        $stmtSrv = $db->prepare("SELECT name FROM services WHERE id = ?");
        $stmtSrv->execute([$pkg['service_id']]);
        $service_real_name = $stmtSrv->fetchColumn() ?: 'Premium Line';

        $db->beginTransaction();
        try {
            $upUser = $db->prepare("UPDATE users SET balance = balance - ? WHERE id = ?");
            $upUser->execute([$pkg['price'], $chat_id]);

            $upStock = $db->prepare("UPDATE stock SET status = 'sold', user_id = ? WHERE id = ?");
            $upStock->execute([$chat_id, $stockItem['id']]);

            $db->commit();
            answerCallback($callback_id, getTextString('purchase_success_cb', $u_lang));
            
            $stmtCount = $db->prepare("SELECT COUNT(*) FROM stock WHERE user_id = ? AND status = 'sold'");
            $stmtCount->execute([$chat_id]);
            $generated_order_id = $stmtCount->fetchColumn();
            if ($generated_order_id <= 0) {
                $generated_order_id = 1;
            }

            if (stripos($service_real_name, 'Abc') !== false) {
                $custom_service_display = "Abc";
            } elseif (stripos($service_real_name, '9proxy') !== false || stripos($service_real_name, '9 proxy') !== false) {
                $custom_service_display = "9-proxy";
            } else {
                $custom_service_display = htmlspecialchars($service_real_name);
            }

            $processed_time = date('Y-m-d h:i A');
            $proxy_bot_link = !empty($stockItem['proxy_checker_link']) ? trim($stockItem['proxy_checker_link']) : '@ProxyCheckerBot';

            $succMsg = getTextString('purchase_success_msg', $u_lang);
            $succMsg = str_replace('{pkg_name}', htmlspecialchars($pkg['name']), $succMsg);
            $succMsg = str_replace('{order_id}', $generated_order_id, $succMsg);
            $succMsg = str_replace('{service_type}', $custom_service_display, $succMsg);
            $succMsg = str_replace('{checker_link}', $proxy_bot_link, $succMsg);
            $succMsg = str_replace('{process_time}', $processed_time, $succMsg);

            // --- REALTIME PARSING FOR INDIVIDUAL CODE TAGS WITHOUT REMOVING LOGIC ---
            $raw_proxy = trim($stockItem['proxy_data']);
            $clean_proxy = preg_replace('/^•\s*Server\s*:\s*/i', '', $raw_proxy);
            $parts = explode(':', $clean_proxy);

            if (count($parts) >= 4) {
                $formatted_proxy = "•\n" .
                                   "• Server : <code>" . htmlspecialchars(trim($parts[0])) . "</code>\n\n" .
                                   "• Port   : <code>" . htmlspecialchars(trim($parts[1])) . "</code>\n\n" .
                                   "• User   : <code>" . htmlspecialchars(trim($parts[2])) . "</code>\n\n" .
                                   "• Pass   : <code>" . htmlspecialchars(trim($parts[3])) . "</code>";
            } else {
                $formatted_proxy = "•\n<code>" . htmlspecialchars($raw_proxy) . "</code>";
            }

            $succMsg = str_replace('{proxy_data}', $formatted_proxy, $succMsg);

            editMessage($chat_id, $message_id, $succMsg, null);

        } catch (Exception $e) {
            $db->rollBack();
            answerCallback($callback_id, getTextString('tx_fault', $u_lang), true);
        }
        http_response_code(200);
        exit;
    }

    if (strpos($text, 'dep_method_') === 0) {
        $method = str_replace('dep_method_', '', $text);
        updateUserState($chat_id, 'deposit_amount', ['method' => $method]);
        sendMessage($chat_id, getTextString('enter_dep_amount', $u_lang, $method), getCancelKeyboard());
        http_response_code(200);
        exit;
    }

    // --- ADMIN PANEL CALLBACK HANDLING ---
    if ($is_user_admin) {
        if ($text === 'adm_main_menu') {
            $force_status_label = (getSystemSetting('force_channel_status') === 'enabled') ? 'Disable Force Join' : 'Enable Force Join';
            $admKeyboard = [
                'inline_keyboard' => [
                    [['text' => '➕ Add Service', 'callback_data' => 'adm_add_srv'], ['text' => '✏️ Edit Service', 'callback_data' => 'adm_edit_srv']],
                    [['text' => '❌ Delete Service', 'callback_data' => 'adm_del_srv'], ['text' => '📦 Add Package', 'callback_data' => 'adm_add_pkg']],
                    [['text' => '⚡ Add Stock', 'callback_data' => 'adm_add_stock_srv'], ['text' => '📊 Statistics', 'callback_data' => 'adm_stats']],
                    [['text' => '👑 Add Admin', 'callback_data' => 'adm_add_admin'], ['text' => '⚙️ Edit Wallets', 'callback_data' => 'adm_edit_wallets']],
                    [['text' => '📢 Set Force Chan', 'callback_data' => 'adm_set_chan'], ['text' => '🔄 '.$force_status_label, 'callback_data' => 'adm_toggle_force_join']],
                    [['text' => '🗑 Remove Force Chan', 'callback_data' => 'adm_remove_chan_view']],
                    [['text' => '✉️ Broadcast Message', 'callback_data' => 'adm_broadcast']],
                    [['text' => '💰 Set Min Deposit', 'callback_data' => 'adm_set_min_dep_menu'], ['text' => '🪙 Set Binance Rate', 'callback_data' => 'adm_set_binance_rate']],
                    [['text' => '🛠 Set Support Admin', 'callback_data' => 'adm_set_support_admin']],
                    [['text' => '🧩 Manage MB Checker', 'callback_data' => 'adm_mb_menu'], ['text' => '🔍 Check Stock', 'callback_data' => 'adm_check_stock_srv']],
                    [['text' => '👤 User Controller', 'callback_data' => 'adm_user_controller_menu']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5217822164362739968\">👑</tg-emoji> <b>Server Admin Management Dashboard:</b>", $admKeyboard);
            http_response_code(200);
            exit;
        }

        // USER CONTROLLER MENU
        if ($text === 'adm_user_controller_menu') {
            $u_ctrl_kb = [
                'inline_keyboard' => [
                    [['text' => '💰 Add Balance', 'callback_data' => 'adm_ctrl_add_bal'], ['text' => '💸 Remove Balance', 'callback_data' => 'adm_ctrl_rem_bal']],
                    [['text' => '🚫 Ban User', 'callback_data' => 'adm_ctrl_ban'], ['text' => '✅ Unban User', 'callback_data' => 'adm_ctrl_unban']],
                    [['text' => '🔍 Search User Details', 'callback_data' => 'adm_ctrl_details']],
                    [['text' => '👥 Last 500 Users List', 'callback_data' => 'adm_ctrl_list_page_0']],
                    [['text' => '⬅️ Back to Admin Menu', 'callback_data' => 'adm_main_menu']]
                ]
            ];
            editMessage($chat_id, $message_id, "<b>👤 User Controller Management Options:</b>", $u_ctrl_kb);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_ctrl_list_page_') === 0) {
            $page = (int)str_replace('adm_ctrl_list_page_', '', $text);
            $offset = $page * 100;
            
            $total_users_count = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
            $limit_users = min($total_users_count, 500);
            
            $stmt = $db->prepare("SELECT id, username, balance, status FROM users ORDER BY id DESC LIMIT 100 OFFSET ?");
            $stmt->execute([$offset]);
            $user_list = $stmt->fetchAll();
            
            if (empty($user_list)) {
                answerCallback($callback_id, "⚠️ No users found on this page!", true);
                http_response_code(200);
                exit;
            }
            
            $response_msg = "<b>👥 Registered Users List (Page " . ($page + 1) . "):</b>\n";
            $response_msg .= "Total users showing in pagination chart (Max 500).\n━━━━━━━━━━━━━━━━━━\n";
            
            foreach ($user_list as $u_item) {
                $status_indicator = ($u_item['status'] === 'banned') ? '🚫' : '✅';
                $response_msg .= "• ID: <code>{$u_item['id']}</code> | @{$u_item['username']} | Bal: <code>{$u_item['balance']} TK</code> {$status_indicator}\n";
            }
            
            $list_kb = [];
            $nav_buttons = [];
            if ($page > 0) {
                $nav_buttons[] = ['text' => '⬅️ Back', 'callback_data' => 'adm_ctrl_list_page_' . ($page - 1)];
            }
            if (($offset + 100) < $limit_users && count($user_list) == 100) {
                $nav_buttons[] = ['text' => 'Next ➡️', 'callback_data' => 'adm_ctrl_list_page_' . ($page + 1)];
            }
            if (!empty($nav_buttons)) {
                $list_kb[] = $nav_buttons;
            }
            $list_kb[] = [['text' => '⬅️ User Controller', 'callback_data' => 'adm_user_controller_menu']];
            
            editMessage($chat_id, $message_id, $response_msg, ['inline_keyboard' => $list_kb]);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_ctrl_add_bal') {
            updateUserState($chat_id, 'ctrl_waiting_add_bal_uid');
            sendMessage($chat_id, "<b>💰 [Add Balance]</b> Enter Target User ID:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_ctrl_rem_bal') {
            updateUserState($chat_id, 'ctrl_waiting_rem_bal_uid');
            sendMessage($chat_id, "<b>💸 [Remove Balance]</b> Enter Target User ID:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_ctrl_ban') {
            updateUserState($chat_id, 'ctrl_waiting_ban_uid');
            sendMessage($chat_id, "<b>🚫 [Ban User]</b> Enter Target User ID to restrict access:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_ctrl_unban') {
            updateUserState($chat_id, 'ctrl_waiting_unban_uid');
            sendMessage($chat_id, "<b>✅ [Unban User]</b> Enter Target User ID to lift restrictions:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_ctrl_details') {
            updateUserState($chat_id, 'ctrl_waiting_details_uid');
            sendMessage($chat_id, "<b>🔍 [User Info Audit]</b> Enter Target User ID:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_check_stock_srv') {
            $stmt = $db->query("SELECT * FROM services");
            $services = $stmt->fetchAll();
            if (empty($services)) {
                answerCallback($callback_id, "⚠️ No active services found!", true);
                http_response_code(200);
                exit;
            }
            $buttons = [];
            foreach ($services as $srv) {
                $buttons[] = [['text' => $srv['name'], 'callback_data' => 'adm_cs_srv_' . $srv['id'], 'icon_custom_emoji_id' => '5229064374403998351']];
            }
            $buttons[] = [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']];
            editMessage($chat_id, $message_id, "<b>[Check Stock] Select service to check package stock structure:</b>", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_cs_srv_') === 0) {
            $srv_id = (int)str_replace('adm_cs_srv_', '', $text);
            $stmt = $db->prepare("SELECT * FROM packages WHERE service_id = ?");
            $stmt->execute([$srv_id]);
            $packages = $stmt->fetchAll();
            if (empty($packages)) {
                answerCallback($callback_id, "⚠️ No packages found inside this service timeline!", true);
                http_response_code(200);
                exit;
            }
            $buttons = [];
            foreach ($packages as $pkg) {
                $buttons[] = [['text' => $pkg['name'], 'callback_data' => 'adm_cs_pkg_' . $pkg['id'], 'icon_custom_emoji_id' => '5474667187258006816']];
            }
            $buttons[] = [['text' => 'Back to Services', 'callback_data' => 'adm_check_stock_srv', 'icon_custom_emoji_id' => '5438317325541448375']];
            editMessage($chat_id, $message_id, "<b>Select specific Package to audit operational stock level:</b>", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_cs_pkg_') === 0) {
            $pkg_id = (int)str_replace('adm_cs_pkg_', '', $text);
            $stmt = $db->prepare("SELECT COUNT(*) FROM stock WHERE package_id = ? AND status = 'available'");
            $stmt->execute([$pkg_id]);
            $avail_stock = $stmt->fetchColumn();

            $stmtPkg = $db->prepare("SELECT name FROM packages WHERE id = ?");
            $stmtPkg->execute([$pkg_id]);
            $pkg_name = $stmtPkg->fetchColumn() ?: 'Unknown';

            answerCallback($callback_id, "Stock Count: {$avail_stock} Proxies", true);
            
            $buttons = [[['text' => 'Back to Services', 'callback_data' => 'adm_check_stock_srv', 'icon_custom_emoji_id' => '5438317325541448375']]];
            editMessage($chat_id, $message_id, "<b>📊 Package Audit Summary:</b>\n\n• Package Name: <code>{$pkg_name}</code>\n• Total Available Stock: <code>{$avail_stock}</code> Proxies/Data Nodes.", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_mb_menu') {
            $mb_kb = [
                'inline_keyboard' => [
                    [['text' => 'Add MB Package', 'callback_data' => 'adm_mb_add', 'icon_custom_emoji_id' => '5463595701407587747'], ['text' => 'Delete MB Package', 'callback_data' => 'adm_mb_del_list', 'icon_custom_emoji_id' => '5210952531676504517']],
                    [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5251203410396458957\">🛡</tg-emoji> <b>MB CHECKER Admin Dashboard Configurations Channel:</b>", $mb_kb);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_mb_add') {
            updateUserState($chat_id, 'admin_mb_waiting_name');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5395444784611480792\">✏️</tg-emoji> Enter MB Package/Bot Display Name (e.g., `9proxy cheker bot`):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_mb_del_list') {
            $packages = $db->query("SELECT * FROM mb_checker_packages")->fetchAll();
            if (empty($packages)) {
                answerCallback($callback_id, "⚠️ No packages loaded under MB CHECKER data charts!", true);
                http_response_code(200);
                exit;
            }
            $buttons = [];
            foreach ($packages as $p) {
                $buttons[] = [['text' => $p['name'], 'callback_data' => 'adm_mb_confirm_del_' . $p['id'], 'icon_custom_emoji_id' => '5210952531676504517']];
            }
            $buttons[] = [['text' => 'Back', 'callback_data' => 'adm_mb_menu']];
            editMessage($chat_id, $message_id, "<b>Select target MB Checker entity node to erase from index charts permanently:</b>", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_mb_confirm_del_') === 0) {
            $id = (int)str_replace('adm_mb_confirm_del_', '', $text);
            $db->prepare("DELETE FROM mb_checker_packages WHERE id = ?")->execute([$id]);
            answerCallback($callback_id, "Package successfully destroyed.");
            $packages = $db->query("SELECT * FROM mb_checker_packages")->fetchAll();
            $buttons = [];
            foreach ($packages as $p) {
                $buttons[] = [['text' => $p['name'], 'callback_data' => 'adm_mb_confirm_del_' . $p['id'], 'icon_custom_emoji_id' => '5210952531676504517']];
            }
            $buttons[] = [['text' => 'Back', 'callback_data' => 'adm_mb_menu']];
            editMessage($chat_id, $message_id, "<b>Select target MB Checker entity node to erase from index charts permanently:</b>", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_set_min_dep_menu') {
            $min_dep_kb = [
                'inline_keyboard' => [
                    [['text' => 'bKash Limit', 'callback_data' => 'adm_mdep_bKash'], ['text' => 'Nagad Limit', 'callback_data' => 'adm_mdep_Nagad']],
                    [['text' => 'Binance Limit', 'callback_data' => 'adm_mdep_Binance']],
                    [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']]
                ]
            ];
            editMessage($chat_id, $message_id, "<b>Select Wallet to Change Minimum Deposit Limit:</b>", $min_dep_kb);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_mdep_') === 0) {
            $target_method = str_replace('adm_mdep_', '', $text);
            updateUserState($chat_id, 'admin_saving_min_deposit_for_method', ['method' => $target_method]);
            $unit = (strcasecmp($target_method, 'Binance') === 0) ? 'USD' : 'TK';
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5409048419211682843\">💵</tg-emoji> Enter new Minimum Deposit Amount for <b>{$target_method}</b> (Numbers only in {$unit}):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_set_binance_rate') {
            updateUserState($chat_id, 'admin_saving_binance_rate');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5296437653770608702\">🪙</tg-emoji> Enter USD to BDT Conversion Rate for Binance (e.g. 128):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_set_support_admin') {
            updateUserState($chat_id, 'admin_saving_support_username');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5443038326535759644\">💬</tg-emoji> Enter Support Admin Username (Without @, e.g. abcproxyseller1):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_toggle_force_join') {
            $current_status = getSystemSetting('force_channel_status') ?: 'disabled';
            $new_status = ($current_status === 'enabled') ? 'disabled' : 'enabled';
            $stmt = $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES ('force_channel_status', ?)");
            $stmt->execute([$new_status]);
            answerCallback($callback_id, "Force Join set to: " . strtoupper($new_status), true);
            $force_status_label = ($new_status === 'enabled') ? 'Disable Force Join' : 'Enable Force Join';
            $admKeyboard = [
                'inline_keyboard' => [
                    [['text' => '➕ Add Service', 'callback_data' => 'adm_add_srv'], ['text' => '✏️ Edit Service', 'callback_data' => 'adm_edit_srv']],
                    [['text' => '❌ Delete Service', 'callback_data' => 'adm_del_srv'], ['text' => '📦 Add Package', 'callback_data' => 'adm_add_pkg']],
                    [['text' => '⚡ Add Stock', 'callback_data' => 'adm_add_stock_srv'], ['text' => '📊 Statistics', 'callback_data' => 'adm_stats']],
                    [['text' => '👑 Add Admin', 'callback_data' => 'adm_add_admin'], ['text' => '⚙️ Edit Wallets', 'callback_data' => 'adm_edit_wallets']],
                    [['text' => '📢 Set Force Chan', 'callback_data' => 'adm_set_chan'], ['text' => '🔄 '.$force_status_label, 'callback_data' => 'adm_toggle_force_join']],
                    [['text' => '🗑 Remove Force Chan', 'callback_data' => 'adm_remove_chan_view']],
                    [['text' => '✉️ Broadcast Message', 'callback_data' => 'adm_broadcast']],
                    [['text' => '💰 Set Min Deposit', 'callback_data' => 'adm_set_min_dep_menu'], ['text' => '🪙 Set Binance Rate', 'callback_data' => 'adm_set_binance_rate']],
                    [['text' => '🛠 Set Support Admin', 'callback_data' => 'adm_set_support_admin']],
                    [['text' => '🧩 Manage MB Checker', 'callback_data' => 'adm_mb_menu'], ['text' => '🔍 Check Stock', 'callback_data' => 'adm_check_stock_srv']],
                    [['text' => '👤 User Controller', 'callback_data' => 'adm_user_controller_menu']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5217822164362739968\">👑</tg-emoji> <b>Server Admin Management Dashboard:</b>", $admKeyboard);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_remove_chan_view') {
            $current_chan = getSystemSetting('force_channel_id');
            if (empty($current_chan)) {
                answerCallback($callback_id, "⚠️ No Force Join Channel is currently configured!", true);
                http_response_code(200);
                exit;
            }
            $rmKeyboard = [
                'inline_keyboard' => [
                    [['text' => "Confirm Removal: " . $current_chan, 'callback_data' => 'adm_confirm_remove_chan', 'icon_custom_emoji_id' => '5210952531676504517']],
                    [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5447410659077661506\">🌐</tg-emoji> <b>Current Force Join Target:</b>\n\n<code>{$current_chan}</code>\n\nClick the button below if you want to completely erase force join channel requirements.", $rmKeyboard);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_confirm_remove_chan') {
            $db->prepare("DELETE FROM system_config WHERE setting_key IN ('force_channel_id', 'force_channel_link', 'force_channel_status')")->execute();
            answerCallback($callback_id, "✔️ Force Channel Requirement Removed!", true);
            $force_status_label = 'Enable Force Join';
            $admKeyboard = [
                'inline_keyboard' => [
                    [['text' => '➕ Add Service', 'callback_data' => 'adm_add_srv'], ['text' => '✏️ Edit Service', 'callback_data' => 'adm_edit_srv']],
                    [['text' => '❌ Delete Service', 'callback_data' => 'adm_del_srv'], ['text' => '📦 Add Package', 'callback_data' => 'adm_add_pkg']],
                    [['text' => '⚡ Add Stock', 'callback_data' => 'adm_add_stock_srv'], ['text' => '📊 Statistics', 'callback_data' => 'adm_stats']],
                    [['text' => '👑 Add Admin', 'callback_data' => 'adm_add_admin'], ['text' => '⚙️ Edit Wallets', 'callback_data' => 'adm_edit_wallets']],
                    [['text' => '📢 Set Force Chan', 'callback_data' => 'adm_set_chan'], ['text' => '🔄 '.$force_status_label, 'callback_data' => 'adm_toggle_force_join']],
                    [['text' => '🗑 Remove Force Chan', 'callback_data' => 'adm_remove_chan_view']],
                    [['text' => '✉️ Broadcast Message', 'callback_data' => 'adm_broadcast']],
                    [['text' => '💰 Set Min Deposit', 'callback_data' => 'adm_set_min_dep_menu'], ['text' => '🪙 Set Binance Rate', 'callback_data' => 'adm_set_binance_rate']],
                    [['text' => '🛠 Set Support Admin', 'callback_data' => 'adm_set_support_admin']],
                    [['text' => '🧩 Manage MB Checker', 'callback_data' => 'adm_mb_menu'], ['text' => '🔍 Check Stock', 'callback_data' => 'adm_check_stock_srv']],
                    [['text' => '👤 User Controller', 'callback_data' => 'adm_user_controller_menu']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5217822164362739968\">👑</tg-emoji> <b>Server Admin Management Dashboard:</b>", $admKeyboard);
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_add_stock_srv') {
            $stmt = $db->query("SELECT * FROM services");
            $services = $stmt->fetchAll();
            if (empty($services)) {
                answerCallback($callback_id, "⚠️ No active services found. Create a service node first!", true);
                http_response_code(200);
                exit;
            }
            $buttons = [];
            foreach ($services as $srv) {
                $buttons[] = [['text' => $srv['name'], 'callback_data' => 'adm_stk_sel_pkg_' . $srv['id'], 'icon_custom_emoji_id' => '5474667187258006816']];
            }
            $buttons[] = [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5229064374403998351\">🛍</tg-emoji> <b>Select Target Service Line:</b>", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_stk_sel_pkg_') === 0) {
            $srv_id = (int)str_replace('adm_stk_sel_pkg_', '', $text);
            $stmt = $db->prepare("SELECT * FROM packages WHERE service_id = ?");
            $stmt->execute([$srv_id]);
            $packages = $stmt->fetchAll();
            if (empty($packages)) {
                answerCallback($callback_id, "⚠️ No packages found under this service!", true);
                http_response_code(200);
                exit;
            }
            $buttons = [];
            foreach ($packages as $pkg) {
                $buttons[] = [['text' => $pkg['name'], 'callback_data' => 'adm_input_stock_' . $pkg['id'], 'icon_custom_emoji_id' => '5229064374403998351']];
            }
            $buttons[] = [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5229064374403998351\">🛍</tg-emoji> <b>Select Target Package Line:</b>", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }

        if (strpos($text, 'adm_input_stock_') === 0) {
            $pkg_id = (int)str_replace('adm_input_stock_', '', $text);
            updateUserState($chat_id, 'admin_add_existing_package_stock', ['package_id' => $pkg_id]);
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5233326571099534068\">💸</tg-emoji> <b>Paste your proxy data credentials text block:</b>\n\nYou can add multiple proxies at once. Use standard continuous lines as received.", getCancelKeyboard());
            http_response_code(200);
            exit;
        }

        if ($text === 'adm_edit_wallets') {
            $wallet_kb = [
                'inline_keyboard' => [
                    [['text' => 'bKash Address', 'callback_data' => 'adm_wal_bKash', 'icon_custom_emoji_id' => '5341715473882955310'], ['text' => 'Nagad Address', 'callback_data' => 'adm_wal_Nagad', 'icon_custom_emoji_id' => '5341715473882955310']],
                    [['text' => 'Binance Pay ID', 'callback_data' => 'adm_wal_Binance', 'icon_custom_emoji_id' => '5409048419211682843']],
                    [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5341715473882955310\">⚙️</tg-emoji> <b>Select Payment Method Node to Modify:</b>", $wallet_kb);
            http_response_code(200);
            exit;
        }
        if (strpos($text, 'adm_wal_') === 0) {
            $w_method = str_replace('adm_wal_', '', $text);
            updateUserState($chat_id, 'admin_saving_wallet_address', ['method' => $w_method]);
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5395444784611480792\">✏️</tg-emoji> Provide new address data details or instructions text for <b>{$w_method}</b>:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_set_chan') {
            updateUserState($chat_id, 'admin_set_channel_id');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5447410659077661506\">🌐</tg-emoji> Paste Channel Username identifier or ID link (e.g., `@MyChannel` or `-10012345678`):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_add_srv') {
            updateUserState($chat_id, 'admin_add_service_name');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5395444784611480792\">✏️</tg-emoji> Write out Name value for new Service node (e.g., `Premium SOCKS5 Line`):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_edit_srv' || $text === 'adm_del_srv') {
            $stmt = $db->query("SELECT * FROM services");
            $services = $stmt->fetchAll();
            $buttons = [];
            $action = ($text === 'adm_edit_srv') ? 'adm_mod_editsrv_' : 'adm_mod_delsrv_';
            foreach ($services as $srv) {
                $buttons[] = [['text' => $srv['name'], 'callback_data' => $action . $srv['id'], 'icon_custom_emoji_id' => '5474667187258006816']];
            }
            $buttons[] = [['text' => 'Back to Menu', 'callback_data' => 'adm_main_menu', 'icon_custom_emoji_id' => '5438317325541448375']];
            editMessage($chat_id, $message_id, "Choose specific Target Service to update/erase:", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }
        if (strpos($text, 'adm_mod_editsrv_' ) === 0) {
            $srv_id = (int)str_replace('adm_mod_editsrv_', '', $text);
            updateUserState($chat_id, 'admin_edit_service_name', ['service_id' => $srv_id]);
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5395444784611480792\">✏️</tg-emoji> Enter the new title/name for this Service node:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if (strpos($text, 'adm_mod_delsrv_') === 0) {
            $id = (int)str_replace('adm_mod_delsrv_', '', $text);
            $db->prepare("DELETE FROM services WHERE id = ?")->execute([$id]);
            answerCallback($callback_id, "Service structural entity deleted.");
            
            $force_status_label = (getSystemSetting('force_channel_status') === 'enabled') ? 'Disable Force Join' : 'Enable Force Join';
            $admKeyboard = [
                'inline_keyboard' => [
                    [['text' => '➕ Add Service', 'callback_data' => 'adm_add_srv'], ['text' => '✏️ Edit Service', 'callback_data' => 'adm_edit_srv']],
                    [['text' => '❌ Delete Service', 'callback_data' => 'adm_del_srv'], ['text' => '📦 Add Package', 'callback_data' => 'adm_add_pkg']],
                    [['text' => '⚡ Add Stock', 'callback_data' => 'adm_add_stock_srv'], ['text' => '📊 Statistics', 'callback_data' => 'adm_stats']],
                    [['text' => '👑 Add Admin', 'callback_data' => 'adm_add_admin'], ['text' => '⚙️ Edit Wallets', 'callback_data' => 'adm_edit_wallets']],
                    [['text' => '📢 Set Force Chan', 'callback_data' => 'adm_set_chan'], ['text' => '🔄 '.$force_status_label, 'callback_data' => 'adm_toggle_force_join']],
                    [['text' => '🗑 Remove Force Chan', 'callback_data' => 'adm_remove_chan_view']],
                    [['text' => '✉️ Broadcast Message', 'callback_data' => 'adm_broadcast']],
                    [['text' => '💰 Set Min Deposit', 'callback_data' => 'adm_set_min_dep_menu'], ['text' => '🪙 Set Binance Rate', 'callback_data' => 'adm_set_binance_rate']],
                    [['text' => '🛠 Set Support Admin', 'callback_data' => 'adm_set_support_admin']],
                    [['text' => '🧩 Manage MB Checker', 'callback_data' => 'adm_mb_menu'], ['text' => '🔍 Check Stock', 'callback_data' => 'adm_check_stock_srv']],
                    [['text' => '👤 User Controller', 'callback_data' => 'adm_user_controller_menu']]
                ]
            ];
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5217822164362739968\">👑</tg-emoji> <b>Server Admin Management Dashboard:</b>", $admKeyboard);
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_add_pkg') {
            $stmt = $db->query("SELECT * FROM services");
            $services = $stmt->fetchAll();
            $buttons = [];
            foreach ($services as $srv) {
                $buttons[] = [['text' => $srv['name'], 'callback_data' => 'adm_sel_srv_for_pkg_' . $srv['id'], 'icon_custom_emoji_id' => '5229064374403998351']];
            }
            editMessage($chat_id, $message_id, "Map this new package allocation item underneath service:", ['inline_keyboard' => $buttons]);
            http_response_code(200);
            exit;
        }
        if (strpos($text, 'adm_sel_srv_for_pkg_') === 0) {
            $srv_id = (int)str_replace('adm_sel_srv_for_pkg_', '', $text);
            updateUserState($chat_id, 'admin_add_package_name', ['service_id' => $srv_id]);
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5395444784611480792\">✏️</tg-emoji> Define title string for Package (e.g., `10GB Highspeed Tier`):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_add_admin') {
            updateUserState($chat_id, 'admin_add_secondary_id');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5391112412445288650\">🥸</tg-emoji> Feed target profile numeric Telegram User ID value to add as secondary admin:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_stats') {
            $total_users = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
            $total_sales = $db->query("SELECT COUNT(*) FROM stock WHERE status='sold'")->fetchColumn();
            $total_deposits = $db->query("SELECT SUM(amount) FROM deposits WHERE status='approved'")->fetchColumn() ?? 0;
            $total_stock = $db->query("SELECT COUNT(*) FROM stock WHERE status='available'")->fetchColumn();
            $stats = "<tg-emoji emoji-id=\"5231200819986047254\">📊</tg-emoji> <b>System Realtime Analytics Data Summary:</b>\n\n• Total Registered Database Users: {$total_users}\n• Outbound Proxy Sales Volume Count: {$total_sales}\n• Verified Accumulated Revenue Volume: {$total_deposits} TK\n• Live Operational Proxies Remaining In Stock: {$total_stock}\n";
            sendMessage($chat_id, $stats);
            http_response_code(200);
            exit;
        }
        if ($text === 'adm_broadcast') {
            updateUserState($chat_id, 'admin_broadcast_msg');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5424818078833715060\">📣</tg-emoji> Submit text content details to dispatch broadcast updates globally:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if (strpos($text, 'approve_dep_') === 0) {
            $dep_id = (int)str_replace('approve_dep_', '', $text);
            $stmt = $db->prepare("SELECT * FROM deposits WHERE id = ? AND status = 'pending'");
            $stmt->execute([$dep_id]);
            $deposit = $stmt->fetch();
            if ($deposit) {
                $db->beginTransaction();
                try {
                    $db->prepare("UPDATE deposits SET status = 'approved' WHERE id = ?")->execute([$dep_id]);
                    $final_bdt_amount = $deposit['amount'];
                    if (strcasecmp($deposit['method'], 'Binance') === 0) {
                        $rate = floatval(getSystemSetting('binance_conversion_rate') ?: '128');
                        $final_bdt_amount = $deposit['amount'] * $rate;
                    }
                    $db->prepare("UPDATE users SET balance = balance + ? WHERE id = ?")->execute([$final_bdt_amount, $deposit['user_id']]);
                    $db->commit();
                    editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Deposit request instance reference #{$dep_id} approved.");
                    $target_user = getUser($deposit['user_id']);
                    $t_lang = $target_user['lang'] ?? 'en';
                    $appUserMsg = getTextString('dep_approved_user', $t_lang);
                    $appUserMsg = str_replace('{amount}', $final_bdt_amount, $appUserMsg);
                    sendMessage($deposit['user_id'], $appUserMsg);
                } catch (Exception $txEx) {
                    $db->rollBack();
                    answerCallback($callback_id, "Database operation logs mismatch runtime error.", true);
                }
            } else {
                answerCallback($callback_id, "Already processed or missing log transaction record.", true);
            }
            http_response_code(200);
            exit;
        }
        if (strpos($text, 'reject_dep_') === 0) {
            $dep_id = (int)str_replace('reject_dep_', '', $text);
            $db->prepare("UPDATE deposits SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$dep_id]);
            $stmt = $db->prepare("SELECT user_id FROM deposits WHERE id = ?");
            $stmt->execute([$dep_id]);
            $u_id = $stmt->fetchColumn();
            editMessage($chat_id, $message_id, "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Deposit reference sequence #{$dep_id} was rejected.");
            if ($u_id) {
                $target_user = getUser($u_id);
                $t_lang = $target_user['lang'] ?? 'en';
                sendMessage($u_id, getTextString('dep_rejected_user', $t_lang));
            }
            http_response_code(200);
            exit;
        }
    }
}

// --- CORE COMMAND ROUTING ---
if ($text === '/start') {
    updateUserState($chat_id, 'idle');
    sendMessage($chat_id, getTextString('welcome_start', $u_lang), getMainMenu());
    http_response_code(200);
    exit;
}

if ($text === '/admin' && $is_user_admin) {
    updateUserState($chat_id, 'idle');
    $force_status_label = (getSystemSetting('force_channel_status') === 'enabled') ? 'Disable Force Join' : 'Enable Force Join';
    $admKeyboard = [
        'inline_keyboard' => [
            [['text' => '➕ Add Service', 'callback_data' => 'adm_add_srv'], ['text' => '✏️ Edit Service', 'callback_data' => 'adm_edit_srv']],
            [['text' => '❌ Delete Service', 'callback_data' => 'adm_del_srv'], ['text' => '📦 Add Package', 'callback_data' => 'adm_add_pkg']],
            [['text' => '⚡ Add Stock', 'callback_data' => 'adm_add_stock_srv'], ['text' => '📊 Statistics', 'callback_data' => 'adm_stats']],
            [['text' => '👑 Add Admin', 'callback_data' => 'adm_add_admin'], ['text' => '⚙️ Edit Wallets', 'callback_data' => 'adm_edit_wallets']],
            [['text' => '📢 Set Force Chan', 'callback_data' => 'adm_set_chan'], ['text' => '🔄 '.$force_status_label, 'callback_data' => 'adm_toggle_force_join']],
            [['text' => '🗑 Remove Force Chan', 'callback_data' => 'adm_remove_chan_view']],
            [['text' => '✉️ Broadcast Message', 'callback_data' => 'adm_broadcast']],
            [['text' => '💰 Set Min Deposit', 'callback_data' => 'adm_set_min_dep_menu'], ['text' => '🪙 Set Binance Rate', 'callback_data' => 'adm_set_binance_rate']],
            [['text' => '🛠 Set Support Admin', 'callback_data' => 'adm_set_support_admin']],
            [['text' => '🧩 Manage MB Checker', 'callback_data' => 'adm_mb_menu'], ['text' => '🔍 Check Stock', 'callback_data' => 'adm_check_stock_srv']],
            [['text' => '👤 User Controller', 'callback_data' => 'adm_user_controller_menu']]
        ]
    ];
    sendMessage($chat_id, "<tg-emoji emoji-id=\"5217822164362739968\">👑</tg-emoji> <b>Server Admin Management Dashboard:</b>", $admKeyboard);
    http_response_code(200);
    exit;
}

if ($text === 'My Balance') {
    $rate = floatval(getSystemSetting('binance_conversion_rate') ?: '128');
    $usd_bal = ($rate > 0) ? round($user['balance'] / $rate, 2) : 0;
    
    $balText = getTextString('user_dashboard', $u_lang);
    $balText = str_replace('{chat_id}', $chat_id, $balText);
    $balText = str_replace('{username}', ($username !== 'N/A' ? htmlspecialchars($username) : 'None'), $balText);
    $balText = str_replace('{balance}', "<code>" . $user['balance'] . " TK</code> (≈ <code>" . $usd_bal . " USD</code>)", $balText);
    sendMessage($chat_id, $balText);
    http_response_code(200);
    exit;
}

if ($text === 'Buy Proxy' || $text === 'Order Proxy') {
    $stmt = $db->query("SELECT * FROM services");
    $services = $stmt->fetchAll();
    if (empty($services)) {
        sendMessage($chat_id, getTextString('no_srv_available', $u_lang));
        http_response_code(200);
        exit;
    }
    $buttons = [];
    foreach ($services as $srv) {
        $buttons[] = [['text' => $srv['name'], 'callback_data' => "buy_srv_" . $srv['id'], 'icon_custom_emoji_id' => '5229064374403998351']];
    }
    sendMessage($chat_id, getTextString('select_srv', $u_lang), ['inline_keyboard' => $buttons]);
    http_response_code(200);
    exit;
}

if ($text === 'Deposit') {
    $depKeyboard = [
        'inline_keyboard' => [
            [['text' => 'bKash Instant', 'callback_data' => 'dep_method_bKash', 'icon_custom_emoji_id' => '6206317537601264099'], ['text' => 'Nagad Instant', 'callback_data' => 'dep_method_Nagad', 'icon_custom_emoji_id' => '6205988689135277308']],
            [['text' => 'Binance Pay (USDT)', 'callback_data' => 'dep_method_Binance', 'icon_custom_emoji_id' => '5296437653770608702']]
        ]
    ];
    sendMessage($chat_id, getTextString('select_gateway', $u_lang), $depKeyboard);
    http_response_code(200);
    exit;
}

if ($text === 'Support') {
    $support_admin = getSystemSetting('support_admin_username') ?: 'abcproxyseller1';
    if ($u_lang === 'bn') {
        $support_msg = "<tg-emoji emoji-id=\"5443038326535759644\">💬</tg-emoji> Support Center\n\nSupport Admin: @{$support_admin}\n\nবাংলা:\nআপনার সমস্যা/প্রশ্ন এখন লিখে পাঠান।\nআমাদের Admin টিম আপনার মেসেজ দেখে উত্তর দেবে।";
    } else {
        $support_msg = "<tg-emoji emoji-id=\"5443038326535759644\">💬</tg-emoji> Support Center\n\nSupport Admin: @{$support_admin}\n\nEnglish:\nPlease send your problem/question now.\nOur Admin team will review your message and reply as soon as possible.";
    }
    updateUserState($chat_id, 'user_waiting_support_msg');
    sendMessage($chat_id, $support_msg, getCancelKeyboard());
    http_response_code(200);
    exit;
}

if ($text === 'Language') {
    sendMessage($chat_id, getTextString('lang_select_msg', $u_lang), getLanguageInlineKeyboard());
    http_response_code(200);
    exit;
}

if ($text === 'MB CHECKER') {
    $packages = $db->query("SELECT * FROM mb_checker_packages")->fetchAll();
    $buttons = [];
    foreach ($packages as $p) {
        $buttons[] = [['text' => $p['name'], 'url' => $p['url']]];
    }
    
    $display_text = "<tg-emoji emoji-id=\"5251203410396458957\">🧩</tg-emoji> Checker Menu\nযেটাতে যেতে চান, সেটাতে ক্লিক করুন:";
    sendMessage($chat_id, $display_text, ['inline_keyboard' => $buttons]);
    http_response_code(200);
    exit;
}

// --- STATE MACHINE ROUTING ---
if ($user['state'] !== 'idle' && !empty($text)) {

    // --- STATE MACHINE FOR USER CONTROLLER FEATURE ---
    if ($is_user_admin) {
        if ($user['state'] === 'ctrl_waiting_add_bal_uid') {
            $target = getUser($text);
            $state_data['target_uid'] = $text;
            updateUserState($chat_id, 'ctrl_waiting_add_bal_amount', $state_data);
            sendMessage($chat_id, "<b>💰 [Add Balance]</b> Target User: <code>{$text}</code>\nEnter Amount to Add (TK):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($user['state'] === 'ctrl_waiting_add_bal_amount') {
            $amount = floatval($text);
            $target_uid = $state_data['target_uid'];
            if ($amount <= 0) {
                sendMessage($chat_id, "❌ Invalid amount! Enter again:", getCancelKeyboard());
                http_response_code(200);
                exit;
            }
            $db->prepare("UPDATE users SET balance = balance + ? WHERE id = ?")->execute([$amount, $target_uid]);
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, "✅ Successfully added <code>{$amount} TK</code> to User <code>{$target_uid}</code> balance!", getMainMenu());
            sendMessage($target_uid, "💰 <code>{$amount} TK</code> has been added to your balance by Admin.");
            http_response_code(200);
            exit;
        }
        
        if ($user['state'] === 'ctrl_waiting_rem_bal_uid') {
            $target = getUser($text);
            $state_data['target_uid'] = $text;
            updateUserState($chat_id, 'ctrl_waiting_rem_bal_amount', $state_data);
            sendMessage($chat_id, "<b>💸 [Remove Balance]</b> Target User: <code>{$text}</code>\nEnter Amount to Remove (TK):", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        if ($user['state'] === 'ctrl_waiting_rem_bal_amount') {
            $amount = floatval($text);
            $target_uid = $state_data['target_uid'];
            if ($amount <= 0) {
                sendMessage($chat_id, "❌ Invalid amount! Enter again:", getCancelKeyboard());
                http_response_code(200);
                exit;
            }
            $db->prepare("UPDATE users SET balance = MAX(0, balance - ?) WHERE id = ?")->execute([$amount, $target_uid]);
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, "✅ Successfully removed <code>{$amount} TK</code> from User <code>{$target_uid}</code> balance!", getMainMenu());
            sendMessage($target_uid, "💸 <code>{$amount} TK</code> has been removed from your balance by Admin.");
            http_response_code(200);
            exit;
        }

        if ($user['state'] === 'ctrl_waiting_ban_uid') {
            $target_uid = $text;
            $db->prepare("UPDATE users SET status = 'banned' WHERE id = ?")->execute([$target_uid]);
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, "🚫 User <code>{$target_uid}</code> has been successfully banned!", getMainMenu());
            sendMessage($target_uid, "❌ <b>You have been banned from using this bot by the Administrator.</b>");
            http_response_code(200);
            exit;
        }
        if ($user['state'] === 'ctrl_waiting_unban_uid') {
            $target_uid = $text;
            $db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$target_uid]);
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, "✅ User <code>{$target_uid}</code> has been successfully unbanned!", getMainMenu());
            sendMessage($target_uid, "🚀 <b>Your ban has been lifted. You can use the bot now!</b>");
            http_response_code(200);
            exit;
        }

        if ($user['state'] === 'ctrl_waiting_details_uid') {
            $target_uid = $text;
            $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$target_uid]);
            $target_info = $stmt->fetch();
            
            if (!$target_info) {
                sendMessage($chat_id, "❌ User not found in database index. Enter a valid ID:", getCancelKeyboard());
                http_response_code(200);
                exit;
            }
            
            $total_orders = $db->prepare("SELECT COUNT(*) FROM stock WHERE user_id = ? AND status = 'sold'");
            $total_orders->execute([$target_uid]);
            $orders_count = $total_orders->fetchColumn();
            
            $total_dep = $db->prepare("SELECT SUM(amount) FROM deposits WHERE user_id = ? AND status = 'approved'");
            $total_dep->execute([$target_uid]);
            $deposit_sum = $total_dep->fetchColumn() ?: 0;
            
            $details_text = "<b>👤 User Audit Information Tracker</b>\n━━━━━━━━━━━━━━━━━━━━━━\n";
            $details_text .= "• <b>User ID:</b> <code>{$target_info['id']}</code>\n";
            $details_text .= "• <b>Username:</b> @{$target_info['username']}\n";
            $details_text .= "• <b>Wallet Balance:</b> <code>{$target_info['balance']} TK</code>\n";
            $details_text .= "• <b>Profile Status:</b> " . strtoupper($target_info['status']) . "\n";
            $details_text .= "• <b>System Role:</b> " . strtoupper($target_info['role']) . "\n";
            $details_text .= "• <b>Language Select:</b> " . strtoupper($target_info['lang']) . "\n━━━━━━━━━━━━━━━━━━━━━━\n";
            $details_text .= "• 🛍 <b>Total Successful Orders:</b> <code>{$orders_count}</code>\n";
            $details_text .= "• 💰 <b>Total Verified Deposits:</b> <code>{$deposit_sum} TK</code>\n";
            
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, $details_text, getMainMenu());
            http_response_code(200);
            exit;
        }
    }

    if ($user['state'] === 'admin_mb_waiting_name' && $is_user_admin) {
        $state_data['mb_name'] = $text;
        updateUserState($chat_id, 'admin_mb_waiting_url', $state_data);
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5271604874419647061\">🔗</tg-emoji> Provide Checker Bot Invitation Hyperlink Link (e.g., `https://t.me/your_bot_link`):", getCancelKeyboard());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_mb_waiting_url' && $is_user_admin) {
        $stmt = $db->prepare("INSERT INTO mb_checker_packages (name, url) VALUES (?, ?)");
        $stmt->execute([$state_data['mb_name'], $text]);
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> MB Checker Entity configuration saved successfully under active databases index charts!", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_saving_min_deposit_for_method' && $is_user_admin) {
        $val = floatval($text);
        if ($val <= 0) $val = 20;
        $target_method = $state_data['method'];
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES (?, ?)")->execute(['min_deposit_' . $target_method, $val]);
        updateUserState($chat_id, 'idle');
        $unit = (strcasecmp($target_method, 'Binance') === 0) ? 'USD' : 'TK';
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> Minimum Deposit amount for <b>{$target_method}</b> successfully updated to: <b>{$val} {$unit}</b>", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_saving_binance_rate' && $is_user_admin) {
        $val = floatval($text);
        if ($val <= 0) $val = 128;
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES ('binance_conversion_rate', ?)")->execute([$val]);
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> Binance USD to BDT Conversion Rate updated to: <b>{$val} TK</b>", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_saving_support_username' && $is_user_admin) {
        $clean_username = str_replace('@', '', $text);
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES ('support_admin_username', ?)")->execute([$clean_username]);
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> Support Admin Username updated to: @<b>{$clean_username}</b>", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_saving_wallet_address' && $is_user_admin) {
        $method_key = 'wallet_' . $state_data['method'];
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES (?, ?)")->execute([$method_key, $text]);
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> <b>System Update:</b> Destination parameters for <code>{$state_data['method']}</code> updated successfully.", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_set_channel_id' && $is_user_admin) {
        $state_data['chan_id'] = $text;
        updateUserState($chat_id, 'admin_set_channel_url', $state_data);
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5271604874419647061\">🔗</tg-emoji> Provide matching public invitation HTTP URL gateway link (e.g., `https://t.me/MyChannel`):", getCancelKeyboard());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_set_channel_url' && $is_user_admin) {
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES ('force_channel_id', ?)")->execute([$state_data['chan_id']]);
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES ('force_channel_link', ?)")->execute([$text]);
        $db->prepare("INSERT OR REPLACE INTO system_config (setting_key, setting_value) VALUES ('force_channel_status', 'enabled')")->execute();
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> <b>Forced Verification System Online!</b> Target mapped onto channel: <code>{$state_data['chan_id']}</code>", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'deposit_amount') {
        $amount = floatval($text);
        $method = $state_data['method'];
        $min_dep = floatval(getMinDepositForMethod($method));
        if ($amount < $min_dep) {
            sendMessage($chat_id, getTextString('dep_threshold_err', $u_lang, $method), getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        updateUserState($chat_id, 'deposit_trxid', ['method' => $method, 'amount' => $amount]);
        $rate = floatval(getSystemSetting('binance_conversion_rate') ?: '128');
        if (strcasecmp($method, 'Binance') === 0) {
            $binance_uid = getSystemSetting('wallet_Binance') ?: "1916337671";
            $bdt_equivalent = round($amount * $rate, 2);
            $instructions = "<tg-emoji emoji-id=\"5402186569006210455\">💱</tg-emoji> <b>Payment Allocation Instructions:</b>\n\n• Payment Method: {$method}\n• Binance UID: <code>{$binance_uid}</code>\n• Send to Binance: {$amount} USD (≈ {$bdt_equivalent} TK)\n\nউপরের Binance UID-তে {$amount} USD Send করে নিচে ট্রানজ্যাকশন আইডি (Order ID) প্রদান করুন।";
        } else {
            $wallet_address = getSystemSetting('wallet_' . $method) ?: "01916337600";
            $usd_equivalent = ($rate > 0) ? round($amount / $rate, 2) : 0;
            $instructions = "<tg-emoji emoji-id=\"5402186569006210455\">💱</tg-emoji> <b>Payment Allocation Instructions:</b>\n\n• Payment Method: {$method}\n• Send Money Number: <code>{$wallet_address}</code>\n• Send Money Amount: {$amount} TK (≈ {$usd_equivalent} USD)\n\nউপরের নাম্বারে {$amount} TK Send Money করে নিচে ট্রানজ্যাকশন আইডি (TrxID) প্রদান করুন।";
        }
        sendMessage($chat_id, $instructions, getCancelKeyboard());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'deposit_trxid') {
        $trx_id = $text;
        try {
            $stmt = $db->prepare("INSERT INTO deposits (user_id, method, amount, trx_id) VALUES (?, ?, ?, ?)");
            $stmt->execute([$chat_id, $state_data['method'], $state_data['amount'], $trx_id]);
            $inserted_id = $db->lastInsertId();
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, getTextString('dep_logged_user', $u_lang, $state_data['method']), getMainMenu());
            $display_currency = (strcasecmp($state_data['method'], 'Binance') === 0) ? 'USD' : 'TK';
            $admin_msg = "<tg-emoji emoji-id=\"5253742260054409879\">✉️</tg-emoji> <b>Inbound Deposit Audit Ticket</b> (#{$inserted_id})\n\n• 🔍 <b>User ID Reference:</b> <code>{$chat_id}</code>\n• Profile Username: @{$username}\n• Gateway Type: {$state_data['method']}\n• Volume Value: {$state_data['amount']} {$display_currency}\n• Submitted TrxID/Order-ID String: <code>" . htmlspecialchars($trx_id) . "</code>";
            $admin_kb = [
                'inline_keyboard' => [
                    [
                        ['text' => 'Approve', 'callback_data' => 'approve_dep_' . $inserted_id, 'icon_custom_emoji_id' => '5206607081334906820'],
                        ['text' => 'Reject', 'callback_data' => 'reject_dep_' . $inserted_id, 'icon_custom_emoji_id' => '5210952531676504517']
                    ]
                ]
            ];
            sendMessage(MASTER_ADMIN_ID, $admin_msg, $admin_kb);
        } catch (PDOException $e) {
            sendMessage($chat_id, getTextString('dep_collision_err', $u_lang, $state_data['method']), getCancelKeyboard());
        }
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'user_waiting_support_msg') {
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, getTextString('support_dispatched', $u_lang), getMainMenu());
        $support_payload = "<tg-emoji emoji-id=\"5253742260054409879\">✉️</tg-emoji> <b>Inbound User Helpdesk Ticket Request</b>\n\n• 🔍 <b>User ID:</b> <code>{$chat_id}</code>\n• Account: @{$username}\n• Content Details: " . htmlspecialchars($text) . "\n\n💡 <i>To respond, select this text layout entity node and use native Telegram reply stream routing directly.</i>";
        sendMessage(MASTER_ADMIN_ID, $support_payload);
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_add_service_name' && $is_user_admin) {
        try {
            $db->prepare("INSERT INTO services (name) VALUES (?)")->execute([$text]);
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Service type configuration tier `{$text}` successfully mapped onto active databases.", getMainMenu());
        } catch (PDOException $e) {
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Unique constraint violation: Service title tag already exists.");
        }
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_edit_service_name' && $is_user_admin) {
        try {
            $db->prepare("UPDATE services SET name = ? WHERE id = ?")->execute([$text, $state_data['service_id']]);
            updateUserState($chat_id, 'idle');
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Service name updated successfully to `{$text}`.", getMainMenu());
        } catch (PDOException $e) {
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Failed to update service name.");
        }
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_add_package_name' && $is_user_admin) {
        $state_data['package_name'] = $text;
        updateUserState($chat_id, 'admin_add_package_price', $state_data);
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5409048419211682843\">💵</tg-emoji> Specify standard currency pricing value requirement in TK format (numbers only):", getCancelKeyboard());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_add_package_price' && $is_user_admin) {
        $price = floatval($text);
        if ($price <= 0) {
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Invalid numeric input structure value parameters:", getCancelKeyboard());
            http_response_code(200);
            exit;
        }
        $state_data['package_price'] = $price;
        updateUserState($chat_id, 'admin_add_package_stock', $state_data);
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5233326571099534068\">💸</tg-emoji> <b>Paste your proxy data credentials line block:</b>\n\nYou can input multiple proxies at once.", getCancelKeyboard());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_add_package_stock' && $is_user_admin) {
        $raw_block = $text;
        $lines = explode("\n", $raw_block);
        
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO packages (service_id, name, price) VALUES (?, ?, ?)");
            $stmt->execute([$state_data['service_id'], $state_data['package_name'], $state_data['package_price']]);
            $package_id = $db->lastInsertId();

            $stmtStock = $db->prepare("INSERT INTO stock (package_id, proxy_data, proxy_checker_link) VALUES (?, ?, ?)");
            $added = 0;
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line)) {
                    if (stripos($line, 'Server:') === 0 || stripos($line, '• Server :') === 0) {
                        $final_proxy_format = $line;
                    } else {
                        $final_proxy_format = "• Server :" . $line;
                    }
                    $stmtStock->execute([$package_id, $final_proxy_format, NULL]); 
                    $added++;
                }
            }
            $db->commit();
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Package data structure generated cleanly without bot link registration requirement!\n• Name: {$state_data['package_name']}\n• Price: {$state_data['package_price']} TK\n• Stock Entities Injected: {$added}", getMainMenu());
        } catch (Exception $pkgEx) {
            $db->rollBack();
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Structural runtime deployment logic failure.", getMainMenu());
        }
        updateUserState($chat_id, 'idle');
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_add_existing_package_stock' && $is_user_admin) {
        $raw_block = $text;
        $lines = explode("\n", $raw_block);
        
        $db->beginTransaction();
        try {
            $stmtStock = $db->prepare("INSERT INTO stock (package_id, proxy_data, proxy_checker_link) VALUES (?, ?, ?)");
            $added = 0;
            foreach ($lines as $line) {
                $line = trim($line);
                if (!empty($line)) {
                    if (stripos($line, 'Server:') === 0 || stripos($line, '• Server :') === 0) {
                        $final_proxy_format = $line;
                    } else {
                        $final_proxy_format = "• Server :" . $line;
                    }
                    $stmtStock->execute([$state_data['package_id'], $final_proxy_format, NULL]); 
                    $added++;
                }
            }
            $db->commit();
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> <b>Inventory Update Successful!</b>\n• Total proxies pushed into active tables: <code>{$added}</code>", getMainMenu());
        } catch (Exception $stkEx) {
            $db->rollBack();
            sendMessage($chat_id, "<tg-emoji emoji-id=\"5210952531676504517\">❌</tg-emoji> Database error during stock compilation.", getMainMenu());
        }
        updateUserState($chat_id, 'idle');
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_add_secondary_id' && $is_user_admin) {
        $target_id = intval($text);
        if ($target_id <= 0) {
            sendMessage($chat_id, "Syntax exception format validation logic error.");
            http_response_code(200);
            exit;
        }
        $db->prepare("INSERT OR REPLACE INTO users (id, role, lang, status) VALUES (?, 'admin', 'en', 'active')")->execute([$target_id]);
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> User Target Account `{$target_id}` elevated onto system admin charts.", getMainMenu());
        http_response_code(200);
        exit;
    }

    if ($user['state'] === 'admin_broadcast_msg' && $is_user_admin) {
        updateUserState($chat_id, 'idle');
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✔️</tg-emoji> Global deployment broadcast pipeline sequence triggered initialization maps.", getMainMenu());
        $users = $db->query("SELECT id FROM users")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($users as $u) {
            if ((int)$u !== (int)$chat_id) {
                sendMessage($u, $text);
            }
        }
        sendMessage($chat_id, "<tg-emoji emoji-id=\"5206607081334906820\">✅</tg-emoji> Broadcast message transmission completed across total instances nodes.", getMainMenu());
        http_response_code(200);
        exit;
    }
}

// Fallback error handler
sendMessage($chat_id, getTextString('fallback_err', $u_lang));
http_response_code(200);
exit;
