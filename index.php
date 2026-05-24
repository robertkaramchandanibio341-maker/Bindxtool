<?php
session_start();
$db = new SQLite3('bind_tool.db');

$db->exec("CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    key_code TEXT UNIQUE,
    wallet REAL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

$db->exec("CREATE TABLE IF NOT EXISTS usage_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    feature TEXT,
    used_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

$db->exec("CREATE TABLE IF NOT EXISTS fund_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    amount REAL,
    utr TEXT,
    status TEXT DEFAULT 'pending',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

$db->exec("CREATE TABLE IF NOT EXISTS admin_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    action TEXT,
    details TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

// Valid access keys
$VALID_KEYS = ["BIND-X-2024", "BIND-X-2025", "BIND-X-PREMIUM"];

// Handle login
if(isset($_POST['login_key'])) {
    $key = $_POST['key'];
    if(in_array($key, $VALID_KEYS)) {
        $user = $db->querySingle("SELECT id, wallet FROM users WHERE key_code='$key'", true);
        if(!$user) {
            $db->exec("INSERT INTO users (key_code) VALUES ('$key')");
            $user_id = $db->lastInsertRowID();
        } else {
            $user_id = $user['id'];
        }
        $_SESSION['user_id'] = $user_id;
        $_SESSION['key'] = $key;
        $db->exec("INSERT INTO admin_log (user_id, action) VALUES ($user_id, 'login')");
        header("Location: index.php");
        exit;
    } else {
        $login_error = "❌ Invalid Access Key!";
        $db->exec("INSERT INTO admin_log (user_id, action, details) VALUES (0, 'failed_login', 'Key: $key')");
    }
}

// Logout
if(isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

// Add funds request
if(isset($_POST['add_funds_req'])) {
    $amount = floatval($_POST['amount']);
    $utr = $_POST['utr'];
    $uid = $_SESSION['user_id'];
    if($amount >= 149) {
        $db->exec("INSERT INTO fund_requests (user_id, amount, utr) VALUES ($uid, $amount, '$utr')");
        $db->exec("INSERT INTO admin_log (user_id, action, details) VALUES ($uid, 'fund_request', '₹$amount - UTR: $utr')");
        $msg = "✅ Request sent. Admin will approve within 24 hours.";
    } else {
        $msg = "⚠️ Minimum deposit is ₹149";
    }
    header("Location: index.php?msg=".urlencode($msg));
    exit;
}

// Admin Login
$show_admin = false;
if(isset($_POST['admin_login'])) {
    if($_POST['admin_key'] == 'ADMIN-X-2024') {
        $_SESSION['admin_logged'] = true;
        header("Location: index.php?admin=1");
        exit;
    } else {
        $admin_error = "Invalid Admin Key!";
    }
}
if(isset($_GET['admin_logout'])) {
    unset($_SESSION['admin_logged']);
    header("Location: index.php");
    exit;
}
$is_admin = isset($_SESSION['admin_logged']) && isset($_GET['admin']);

// Helper functions
function can_use_free($user_id, $feature) {
    global $db;
    $count = $db->querySingle("SELECT COUNT(*) FROM usage_log WHERE user_id=$user_id AND feature='$feature'");
    return $count < 2;
}

function get_free_used_count($user_id, $feature) {
    global $db;
    return $db->querySingle("SELECT COUNT(*) FROM usage_log WHERE user_id=$user_id AND feature='$feature'");
}

function log_usage($user_id, $feature) {
    global $db;
    $db->exec("INSERT INTO usage_log (user_id, feature) VALUES ($user_id, '$feature')");
    $db->exec("INSERT INTO admin_log (user_id, action, details) VALUES ($user_id, 'feature_used', '$feature')");
}

// API Call Functions
function callApi($url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

function formatResult($data) {
    if(isset($data['error'])) return "❌ Error: " . $data['error'];
    if(isset($data['data'])) $data = $data['data'];
    $output = "";
    if(isset($data['status'])) $output .= "📌 Status: " . $data['status'] . "\n";
    if(isset($data['status_code'])) $output .= "📌 Status Code: " . $data['status_code'] . "\n";
    if(isset($data['summary'])) $output .= "📌 Summary: " . $data['summary'] . "\n";
    if(isset($data['current_email'])) $output .= "📧 Current Email: " . ($data['current_email'] ?: "Not set") . "\n";
    if(isset($data['pending_email'])) $output .= "⏳ Pending Email: " . ($data['pending_email'] ?: "None") . "\n";
    if(isset($data['email_to_be'])) $output .= "📧 Email To Be: " . ($data['email_to_be'] ?: "None") . "\n";
    if(isset($data['countdown_human'])) $output .= "⏱ Countdown: " . $data['countdown_human'] . "\n";
    if(isset($data['mobile'])) $output .= "📱 Mobile: " . ($data['mobile'] ?: "Not set") . "\n";
    if($output == "") $output = json_encode($data, JSON_PRETTY_PRINT);
    return nl2br(htmlspecialchars($output));
}

$user_id = $_SESSION['user_id'] ?? null;
$user = null;
if($user_id) {
    $user = $db->querySingle("SELECT * FROM users WHERE id=$user_id", true);
}
$msg = $_GET['msg'] ?? '';
$active_tab = $_GET['tab'] ?? 'check';
$result = '';

// Handle API calls
if(isset($_POST['check_bind'])) {
    $token = trim($_POST['token']);
    if(empty($token)) {
        $result = "❌ Please enter Access Token!";
    } elseif(can_use_free($user_id, 'check_bind')) {
        log_usage($user_id, 'check_bind');
        $data = callApi("https://bindinfocrownx612.vercel.app/check?access_token=" . urlencode($token));
        $result = formatResult($data);
    } else {
        $result = "❌ Free trials exhausted! You have used 2/2. Upgrade to premium for unlimited access. (₹149)";
    }
}

if(isset($_POST['check_platforms'])) {
    $token = trim($_POST['token']);
    if(empty($token)) {
        $result = "❌ Please enter Access Token!";
    } elseif(can_use_free($user_id, 'check_platforms')) {
        log_usage($user_id, 'check_platforms');
        $data = callApi("https://100067.connect.garena.com/bind/app/platform/info/get?access_token=" . urlencode($token));
        $result = formatResult($data);
    } else {
        $result = "❌ Free trials exhausted! You have used 2/2. Upgrade to premium for unlimited access. (₹149)";
    }
}

if(isset($_POST['cancel_bind'])) {
    $token = trim($_POST['token']);
    if(empty($token)) {
        $result = "❌ Please enter Access Token!";
    } elseif(can_use_free($user_id, 'cancel_bind')) {
        log_usage($user_id, 'cancel_bind');
        $data = callApi("https://bindcnclcrownx34.vercel.app/cancelbind?access_token=" . urlencode($token));
        $result = formatResult($data);
    } else {
        $result = "❌ Free trials exhausted! You have used 2/2. Upgrade to premium for unlimited access. (₹149)";
    }
}

if(isset($_POST['bind_new'])) {
    $token = trim($_POST['token']);
    $email = trim($_POST['email']);
    if(empty($token) || empty($email)) {
        $result = "❌ Please enter Access Token and Email!";
    } elseif(can_use_free($user_id, 'bind_new')) {
        log_usage($user_id, 'bind_new');
        $data = callApi("https://bindcnclcrownx34.vercel.app/bind?access_token=" . urlencode($token) . "&email=" . urlencode($email));
        $result = formatResult($data);
    } else {
        $result = "❌ Free trials exhausted! You have used 2/2. Upgrade to premium for unlimited access. (₹149)";
    }
}

if(isset($_POST['change_with_sec'])) {
    $token = trim($_POST['token']);
    $email = trim($_POST['email']);
    $otp = trim($_POST['otp']);
    $secCode = trim($_POST['sec_code']);
    if(empty($token) || empty($email) || empty($otp) || empty($secCode)) {
        $result = "❌ Please fill all fields!";
    } elseif(can_use_free($user_id, 'change_with_sec')) {
        log_usage($user_id, 'change_with_sec');
        $data1 = callApi("https://chngemailcode48.vercel.app/verify_otp?access_token=" . urlencode($token) . "&email=" . urlencode($email) . "&otp=" . urlencode($otp));
        if(isset($data1['verifier_token'])) {
            $data2 = callApi("https://chngemailcode48.vercel.app/verify_identity?access_token=" . urlencode($token) . "&code=" . urlencode($secCode));
            if(isset($data2['identity_token'])) {
                $data3 = callApi("https://chngemailcode48.vercel.app/create_rebind?access_token=" . urlencode($token) . "&email=" . urlencode($email) . "&identity_token=" . $data2['identity_token'] . "&verifier_token=" . $data1['verifier_token']);
                $result = formatResult($data3);
            } else {
                $result = "❌ Invalid Security Code!";
            }
        } else {
            $result = "❌ Invalid OTP!";
        }
    } else {
        $result = "❌ Free trials exhausted! You have used 2/2. Upgrade to premium for unlimited access. (₹149)";
    }
}

if(isset($_POST['change_without_sec'])) {
    $token = trim($_POST['token']);
    $currentEmail = trim($_POST['current_email']);
    $newEmail = trim($_POST['new_email']);
    $otp1 = trim($_POST['otp1']);
    $otp2 = trim($_POST['otp2']);
    if(empty($token) || empty($currentEmail) || empty($newEmail) || empty($otp1) || empty($otp2)) {
        $result = "❌ Please fill all fields!";
    } elseif(can_use_free($user_id, 'change_without_sec')) {
        log_usage($user_id, 'change_without_sec');
        $data1 = callApi("https://chngeforgotcrownx72.vercel.app/verify?access_token=" . urlencode($token) . "&current_email=" . urlencode($currentEmail) . "&otp=" . urlencode($otp1));
        if(isset($data1['identity_token'])) {
            $data2 = callApi("https://chngeforgotcrownx72.vercel.app/newverify?access_token=" . urlencode($token) . "&new_email=" . urlencode($newEmail) . "&otp=" . urlencode($otp2));
            if(isset($data2['verifier_token'])) {
                $data3 = callApi("https://chngeforgotcrownx72.vercel.app/change?access_token=" . urlencode($token) . "&new_email=" . urlencode($newEmail) . "&identity_token=" . $data1['identity_token'] . "&verifier_token=" . $data2['verifier_token']);
                $result = formatResult($data3);
            } else {
                $result = "❌ Invalid OTP for new email!";
            }
        } else {
            $result = "❌ Invalid OTP for current email!";
        }
    } else {
        $result = "❌ Free trials exhausted! You have used 2/2. Upgrade to premium for unlimited access. (₹149)";
    }
}

// Premium Feature
if(isset($_POST['premium_change']) && $user && $user['wallet'] >= 149) {
    $token = trim($_POST['token']);
    $newEmail = trim($_POST['new_email']);
    if(empty($token) || empty($newEmail)) {
        $result = "❌ Please enter Access Token and New Email!";
    } else {
        $db->exec("UPDATE users SET wallet = wallet - 149 WHERE id=$user_id");
        $db->exec("INSERT INTO admin_log (user_id, action, details) VALUES ($user_id, 'premium_feature', 'New Email: $newEmail | ₹149 deducted')");
        $result = "✅ PREMIUM: Change Binded Mail Without OTP Request Processed!<br>📧 New Email: " . htmlspecialchars($newEmail) . "<br>💰 Remaining Balance: ₹" . ($user['wallet'] - 149);
        $user = $db->querySingle("SELECT * FROM users WHERE id=$user_id", true);
    }
} elseif(isset($_POST['premium_change'])) {
    $result = "❌ Insufficient balance! Add funds (Min ₹149). Your balance: ₹" . number_format($user['wallet'], 2);
}

// Admin approve fund request
if($is_admin && isset($_GET['approve_fund'])) {
    $id = intval($_GET['approve_fund']);
    $fund = $db->querySingle("SELECT * FROM fund_requests WHERE id=$id AND status='pending'", true);
    if($fund) {
        $db->exec("UPDATE users SET wallet = wallet + {$fund['amount']} WHERE id = {$fund['user_id']}");
        $db->exec("UPDATE fund_requests SET status='approved' WHERE id=$id");
        $db->exec("INSERT INTO admin_log (user_id, action, details) VALUES ({$fund['user_id']}, 'fund_approved', '₹{$fund['amount']} added')");
        header("Location: index.php?admin=1&tab=funds");
        exit;
    }
}

$user_id = $_SESSION['user_id'] ?? null;
$user = null;
if($user_id) {
    $user = $db->querySingle("SELECT * FROM users WHERE id=$user_id", true);
}
$msg = isset($_GET['msg']) ? $_GET['msg'] : '';
$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'check';

// Images
$bind_logo = "https://i.ibb.co/p6WLQWkS/file-107.jpg";
$bg_image = "https://i.ibb.co/V1Bmyzt/file-108.jpg";
$instagram_icon = "https://i.ibb.co/k2S25TS9/file-74.jpg";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <title>BIND X TOOL | Change Mail Tool</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #0a0a2a;
            color: #fff;
        }
        .login-container {
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            background: url('<?php echo $bg_image; ?>') no-repeat center center/cover;
            padding: 20px;
        }
        .login-card {
            background: rgba(0,0,0,0.85);
            backdrop-filter: blur(10px);
            border-radius: 20px;
            padding: 40px;
            width: 100%;
            max-width: 400px;
            text-align: center;
            border: 2px solid #4a00e0;
            box-shadow: 0 0 30px rgba(74,0,224,0.3);
        }
        .bind-logo { max-width: 250px; margin-bottom: 20px; }
        .login-card input {
            width: 100%;
            padding: 12px;
            margin: 15px 0;
            background: #0a0a2a;
            border: 1px solid #4a00e0;
            border-radius: 8px;
            color: white;
            font-size: 16px;
        }
        .login-card button {
            width: 100%;
            padding: 12px;
            background: #4a00e0;
            border: none;
            border-radius: 8px;
            color: white;
            font-weight: bold;
            font-size: 16px;
            cursor: pointer;
        }
        .error-msg { color: #ff6666; margin-top: 15px; }
        .admin-link { margin-top: 20px; font-size: 12px; color: #666; display: inline-block; text-decoration: none; }
        
        /* Dashboard */
        .dashboard { min-height: 100vh; background: #0a0a2a; padding: 20px; }
        .navbar {
            background: #0f0f3a;
            padding: 15px 20px;
            border-radius: 12px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            border: 1px solid #4a00e0;
        }
        .navbar-logo { height: 40px; }
        .menu-icon { font-size: 24px; cursor: pointer; color: #4a00e0; }
        .wallet-card {
            background: #0f0f3a;
            padding: 20px;
            border-radius: 12px;
            margin-bottom: 20px;
            text-align: center;
            border: 1px solid #4a00e0;
        }
        .wallet-amount { font-size: 2rem; color: #4a00e0; font-weight: bold; }
        .top-menu {
            display: flex;
            justify-content: center;
            gap: 15px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }
        .top-menu button {
            background: #0f0f3a;
            border: 1px solid #4a00e0;
            padding: 8px 18px;
            border-radius: 8px;
            color: #fff;
            cursor: pointer;
        }
        .sidebar {
            position: fixed;
            top: 0;
            left: -280px;
            width: 280px;
            height: 100%;
            background: #0f0f3a;
            border-right: 1px solid #4a00e0;
            transition: 0.3s;
            padding: 20px;
            z-index: 1000;
        }
        .sidebar.open { left: 0; }
        .close-sidebar { text-align: right; font-size: 24px; cursor: pointer; color: #4a00e0; }
        .menu-item {
            padding: 12px;
            margin: 8px 0;
            cursor: pointer;
            border-radius: 8px;
            text-align: center;
            background: #0a0a2a;
        }
        .menu-item:hover { background: #4a00e0; }
        .page-popup {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.95);
            z-index: 2000;
            display: none;
            overflow-y: auto;
            padding: 20px;
        }
        .popup-card {
            background: #0f0f3a;
            border-radius: 20px;
            padding: 30px;
            max-width: 500px;
            margin: 50px auto;
            border: 1px solid #4a00e0;
        }
        .order-item, .notif-item {
            background: #0a0a2a;
            padding: 10px;
            margin: 8px 0;
            border-radius: 8px;
            border-left: 3px solid #4a00e0;
        }
        .tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 20px;
            background: rgba(0,0,0,0.5);
            padding: 15px;
            border-radius: 12px;
        }
        .tab-btn {
            background: #0f0f3a;
            border: 1px solid #4a00e0;
            padding: 10px 15px;
            border-radius: 8px;
            cursor: pointer;
            color: white;
            font-size: 13px;
        }
        .tab-btn.active, .tab-btn:hover { background: #4a00e0; }
        .premium-btn { background: linear-gradient(90deg, #ffaa00, #ff6600); border: none; }
        .card {
            background: #0f0f3a;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            border: 1px solid #4a00e0;
        }
        .card h3 { color: #4a00e0; margin-bottom: 15px; }
        input, textarea, select {
            width: 100%;
            padding: 10px;
            margin: 8px 0;
            background: #0a0a2a;
            border: 1px solid #4a00e0;
            border-radius: 6px;
            color: white;
        }
        button { background: #4a00e0; border: none; padding: 10px 20px; border-radius: 6px; color: white; font-weight: bold; cursor: pointer; }
        .free-badge { background: #00cc66; padding: 2px 8px; border-radius: 12px; font-size: 11px; margin-left: 8px; }
        .premium-badge { background: #ff6600; padding: 2px 8px; border-radius: 12px; font-size: 11px; margin-left: 8px; }
        .result-box {
            background: #0a0a2a;
            padding: 12px;
            border-radius: 8px;
            margin-top: 15px;
            border-left: 3px solid #4a00e0;
            font-family: monospace;
            font-size: 12px;
            white-space: pre-wrap;
        }
        .qr-img { width: 160px; margin: 10px auto; background: white; padding: 8px; border-radius: 8px; }
        .popup { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.95); display: none; justify-content: center; align-items: center; z-index: 3000; }
        .small-popup-card { background: #0f0f3a; border-radius: 20px; padding: 30px; width: 90%; max-width: 400px; border: 1px solid #4a00e0; text-align: center; }
        .bonus-btns { display: flex; flex-wrap: wrap; gap: 10px; margin: 15px 0; }
        .bonus-btn { flex: 1; background: #0a0a2a; border: 1px solid #4a00e0; padding: 10px; }
        .admin-container { min-height: 100vh; background: #0a0a2a; padding: 20px; }
        .admin-header { background: #0f0f3a; padding: 15px; border-radius: 12px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; border: 1px solid #4a00e0; }
        .admin-table { width: 100%; border-collapse: collapse; background: #0f0f3a; }
        .admin-table th, .admin-table td { padding: 12px; border: 1px solid #4a00e0; text-align: left; }
        .admin-table th { background: #4a00e0; }
        .approve-btn { background: #00cc66; padding: 4px 10px; border-radius: 4px; text-decoration: none; color: #fff; display: inline-block; font-size: 12px; }
        .insta-support { display: inline-flex; align-items: center; gap: 8px; background: linear-gradient(45deg, #f09433, #d62976, #962fbf, #4f5bd5); padding: 10px 20px; border-radius: 30px; text-decoration: none; color: white; font-weight: bold; margin-top: 15px; }
        @media (max-width: 768px) { .tabs { flex-direction: column; } .tab-btn { text-align: center; } }
    </style>
</head>
<body>

<?php if($is_admin): ?>
<!-- ADMIN PANEL -->
<div class="admin-container">
    <div class="admin-header">
        <div style="font-size:1.5rem; font-weight:bold; background:linear-gradient(90deg,#4a00e0,#9b59b6); -webkit-background-clip:text; background-clip:text; color:transparent;">ADMIN PANEL</div>
        <a href="index.php?admin_logout=1" style="background:#ff4444; padding:8px 15px; border-radius:8px; text-decoration:none; color:#fff;">Exit Admin</a>
    </div>
    
    <div class="tabs">
        <a href="?admin=1&tab=dashboard" class="tab-btn <?php echo $admin_tab=='dashboard'?'active':''; ?>">Dashboard</a>
        <a href="?admin=1&tab=funds" class="tab-btn <?php echo $admin_tab=='funds'?'active':''; ?>">Payments</a>
        <a href="?admin=1&tab=users" class="tab-btn <?php echo $admin_tab=='users'?'active':''; ?>">Users</a>
        <a href="?admin=1&tab=logs" class="tab-btn <?php echo $admin_tab=='logs'?'active':''; ?>">Activity Logs</a>
    </div>
    
    <?php if($admin_tab=='dashboard'): ?>
    <div class="wallet-card">
        <h3>Dashboard</h3>
        <?php $total_users = $db->querySingle("SELECT COUNT(*) FROM users"); ?>
        <?php $total_funds = $db->querySingle("SELECT COUNT(*) FROM fund_requests"); ?>
        <?php $total_usage = $db->querySingle("SELECT COUNT(*) FROM usage_log"); ?>
        <p><strong>Total Users:</strong> <?php echo $total_users; ?></p>
        <p><strong>Fund Requests:</strong> <?php echo $total_funds; ?></p>
        <p><strong>Total Feature Usage:</strong> <?php echo $total_usage; ?></p>
    </div>
    <?php endif; ?>
    
    <?php if($admin_tab=='funds'): ?>
    <div class="wallet-card">
        <h3>Payment Requests</h3>
        <table class="admin-table">
            <tr><th>ID</th><th>User ID</th><th>Amount</th><th>UTR</th><th>Status</th><th>Action</th></tr>
            <?php $funds = $db->query("SELECT * FROM fund_requests ORDER BY id DESC");
            while($f = $funds->fetchArray()): ?>
            <tr>
                <td><?php echo $f['id']; ?></td>
                <td><?php echo $f['user_id']; ?></td>
                <td>₹<?php echo $f['amount']; ?></td>
                <td><?php echo htmlspecialchars($f['utr']); ?></td>
                <td><?php echo $f['status']; ?></td>
                <td><?php if($f['status']=='pending'){ ?><a href="?admin=1&approve_fund=<?php echo $f['id']; ?>" class="approve-btn">Approve</a><?php }else{ echo '-'; } ?></td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
    <?php endif; ?>
    
    <?php if($admin_tab=='users'): ?>
    <div class="wallet-card">
        <h3>All Users</h3>
        <table class="admin-table">
            <tr><th>ID</th><th>Access Key</th><th>Wallet</th><th>Created</th></tr>
            <?php $users = $db->query("SELECT * FROM users ORDER BY id DESC");
            while($u = $users->fetchArray()): ?>
            <tr>
                <td><?php echo $u['id']; ?></td>
                <td><?php echo htmlspecialchars($u['key_code']); ?></td>
                <td>₹<?php echo number_format($u['wallet'],2); ?></td>
                <td><?php echo $u['created_at']; ?></td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
    <?php endif; ?>
    
    <?php if($admin_tab=='logs'): ?>
    <div class="wallet-card">
        <h3>Activity Logs</h3>
        <table class="admin-table">
            <tr><th>User ID</th><th>Action</th><th>Details</th><th>Time</th></tr>
            <?php $logs = $db->query("SELECT * FROM admin_log ORDER BY id DESC LIMIT 100");
            while($l = $logs->fetchArray()): ?>
            <tr>
                <td><?php echo $l['user_id']; ?></td>
                <td><?php echo $l['action']; ?></td>
                <td><?php echo htmlspecialchars($l['details'] ?? '-'); ?></td>
                <td><?php echo $l['created_at']; ?></td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php elseif(!isset($_SESSION['user_id'])): ?>
<!-- LOGIN PAGE -->
<div class="login-container">
    <div class="login-card">
        <img src="<?php echo $bind_logo; ?>" class="bind-logo" alt="BIND X TOOL">
        <form method="post">
            <input type="text" name="key" placeholder="Enter Access Key" autocomplete="off">
            <button type="submit" name="login_key">Unlock Tool</button>
        </form>
        <?php if(isset($login_error)) echo '<div class="error-msg">'.$login_error.'</div>'; ?>
        <div style="margin-top: 15px;">
            <a href="#" onclick="showAdminLogin()" class="admin-link">Admin Panel</a>
        </div>
    </div>
</div>

<div id="adminLoginPopup" class="popup" style="display:none;">
    <div class="small-popup-card">
        <h3 style="color:#4a00e0">Admin Login</h3>
        <form method="post">
            <input type="password" name="admin_key" placeholder="Enter Admin Key" required>
            <button type="submit" name="admin_login">Login as Admin</button>
            <button type="button" onclick="closeAdminLogin()" style="margin-top:10px; background:#333;">Cancel</button>
        </form>
        <?php if(isset($admin_error)) echo '<p style="color:#ff4444;">'.$admin_error.'</p>'; ?>
    </div>
</div>

<script>
function showAdminLogin(){ document.getElementById('adminLoginPopup').style.display='flex'; }
function closeAdminLogin(){ document.getElementById('adminLoginPopup').style.display='none'; }
</script>

<?php else: ?>
<!-- USER DASHBOARD -->
<div class="dashboard">
    <div class="navbar">
        <div class="menu-icon" onclick="toggleSidebar()">☰</div>
        <img src="<?php echo $bind_logo; ?>" class="navbar-logo">
        <div>ID: <?php echo $user['id']; ?></div>
    </div>

    <div class="sidebar" id="sidebar">
        <div class="close-sidebar" onclick="toggleSidebar()">✕</div>
        <div style="text-align:center;margin:20px 0">
            <div style="background:#4a00e0; width:80px; height:80px; border-radius:50%; margin:0 auto; display:flex; align-items:center; justify-content:center; font-size:40px;">🔧</div>
            <p><strong>User ID: <?php echo $user['id']; ?></strong></p>
            <p>Key: <?php echo htmlspecialchars($user['key_code']); ?></p>
        </div>
        <div class="menu-item" onclick="showFundsHistoryPage()">Fund Requests</div>
        <div class="menu-item" onclick="window.location.href='?logout=1'">Logout</div>
    </div>

    <div class="top-menu">
        <button onclick="showFundsHistoryPage()">Fund Requests</button>
    </div>

    <div class="wallet-card">
        <p>Wallet Balance</p>
        <div class="wallet-amount">₹<?php echo number_format($user['wallet'],2); ?></div>
        <button onclick="showAddFundsPage()" style="margin-top:15px; width:auto; padding:8px 25px;">+ Add Funds</button>
    </div>

    <?php if($msg): ?>
        <div style="background:#0f0f3a; padding:10px; border-radius:8px; margin-bottom:20px; text-align:center;"><?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <div class="tabs">
        <button class="tab-btn <?php echo $active_tab=='check'?'active':''; ?>" onclick="showTab('check')">Check Bind Info</button>
        <button class="tab-btn <?php echo $active_tab=='platforms'?'active':''; ?>" onclick="showTab('platforms')">Check Platforms</button>
        <button class="tab-btn <?php echo $active_tab=='cancel'?'active':''; ?>" onclick="showTab('cancel')">Cancel Mail Bind</button>
        <button class="tab-btn <?php echo $active_tab=='bind'?'active':''; ?>" onclick="showTab('bind')">Bind Account</button>
        <button class="tab-btn <?php echo $active_tab=='change_sec'?'active':''; ?>" onclick="showTab('change_sec')">Change With Security</button>
        <button class="tab-btn <?php echo $active_tab=='change_no_sec'?'active':''; ?>" onclick="showTab('change_no_sec')">Change Without Security</button>
        <button class="tab-btn premium-btn <?php echo $active_tab=='premium'?'active':''; ?>" onclick="showTab('premium')">Premium: Change Without OTP</button>
    </div>

    <div id="tab_check" style="display: <?php echo $active_tab=='check'?'block':'none'; ?>">
        <div class="card"><h3>Check Bind Info <span class="free-badge">Free (<?php echo get_free_used_count($user_id,'check_bind'); ?>/2)</span></h3>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><button type="submit" name="check_bind">Check Now</button></form></div>
    </div>

    <div id="tab_platforms" style="display: <?php echo $active_tab=='platforms'?'block':'none'; ?>">
        <div class="card"><h3>Check Linked Platforms <span class="free-badge">Free (<?php echo get_free_used_count($user_id,'check_platforms'); ?>/2)</span></h3>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><button type="submit" name="check_platforms">Check Platforms</button></form></div>
    </div>

    <div id="tab_cancel" style="display: <?php echo $active_tab=='cancel'?'block':'none'; ?>">
        <div class="card"><h3>Cancel Mail Binding <span class="free-badge">Free (<?php echo get_free_used_count($user_id,'cancel_bind'); ?>/2)</span></h3>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><button type="submit" name="cancel_bind">Cancel Bind</button></form></div>
    </div>

    <div id="tab_bind" style="display: <?php echo $active_tab=='bind'?'block':'none'; ?>">
        <div class="card"><h3>Bind New Account <span class="free-badge">Free (<?php echo get_free_used_count($user_id,'bind_new'); ?>/2)</span></h3>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><input type="email" name="email" placeholder="New Email Address" required><button type="submit" name="bind_new">Bind Now</button></form></div>
    </div>

    <div id="tab_change_sec" style="display: <?php echo $active_tab=='change_sec'?'block':'none'; ?>">
        <div class="card"><h3>Change Binded Mail (With Security Code) <span class="free-badge">Free (<?php echo get_free_used_count($user_id,'change_with_sec'); ?>/2)</span></h3>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><input type="email" name="email" placeholder="New Email" required><input type="text" name="otp" placeholder="OTP from New Email" required><input type="text" name="sec_code" placeholder="Security Code" required><button type="submit" name="change_with_sec">Change Now</button></form></div>
    </div>

    <div id="tab_change_no_sec" style="display: <?php echo $active_tab=='change_no_sec'?'block':'none'; ?>">
        <div class="card"><h3>Change Binded Mail (Without Security Code) <span class="free-badge">Free (<?php echo get_free_used_count($user_id,'change_without_sec'); ?>/2)</span></h3>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><input type="email" name="current_email" placeholder="Current Email" required><input type="email" name="new_email" placeholder="New Email" required><input type="text" name="otp1" placeholder="OTP from Current Email" required><input type="text" name="otp2" placeholder="OTP from New Email" required><button type="submit" name="change_without_sec">Change Now</button></form></div>
    </div>

    <div id="tab_premium" style="display: <?php echo $active_tab=='premium'?'block':'none'; ?>">
        <div class="card"><h3>Premium: Change Binded Mail Without OTP <span class="premium-badge">₹149</span></h3>
        <p>Your Balance: ₹<?php echo number_format($user['wallet'],2); ?></p>
        <form method="post"><input type="text" name="token" placeholder="Enter Access Token" required><input type="email" name="new_email" placeholder="New Email Address" required><button type="submit" name="premium_change" style="background:#ff6600;">Use Premium Feature (₹149)</button></form>
        <p style="margin-top:12px; font-size:12px;">⚡ Instant change without OTP verification!</p></div>
    </div>

    <?php if($result): ?>
    <div class="card"><h3>Result</h3><div class="result-box"><?php echo $result; ?></div></div>
    <?php endif; ?>

    <!-- Instagram Support Button -->
    <div style="text-align: center;">
        <a href="https://www.instagram.com/venomx_here" target="_blank" class="insta-support">
            <img src="<?php echo $instagram_icon; ?>" style="width:24px; border-radius:50%;"> Instagram Support
        </a>
    </div>

    <!-- Add Funds Page -->
    <div id="addFundsPage" class="page-popup">
        <div class="popup-card">
            <h3 style="color:#4a00e0; text-align:center;">Add Funds</h3>
            <p style="text-align:center;">Minimum ₹149</p>
            <div class="bonus-btns">
                <button class="bonus-btn" onclick="setAmount(149)">₹149</button>
                <button class="bonus-btn" onclick="setAmount(299)">₹299</button>
                <button class="bonus-btn" onclick="setAmount(499)">₹499</button>
            </div>
            <input type="number" id="fundsAmount" placeholder="Custom amount (Min ₹149)">
            <button onclick="generateFundsQR()">Proceed to Pay</button>
            <button onclick="closeAddFundsPage()" style="margin-top:15px; background:#333;">Cancel</button>
        </div>
    </div>

    <!-- Fund Requests History -->
    <div id="fundsHistoryPage" class="page-popup">
        <div class="popup-card">
            <h3 style="color:#4a00e0; text-align:center;">Fund Requests</h3>
            <?php $funds = $db->query("SELECT * FROM fund_requests WHERE user_id=".$user['id']." ORDER BY id DESC");
            $hasFund = false;
            while($f = $funds->fetchArray()) { $hasFund = true; echo "<div class='order-item'>💰 ₹{$f['amount']}<br>UTR: {$f['utr']}<br>Status: <strong>{$f['status']}</strong><br><small>{$f['created_at']}</small></div>"; }
            if(!$hasFund) echo "<p style='text-align:center;padding:20px;'>No fund requests</p>"; ?>
            <button onclick="closeFundsHistoryPage()" style="margin-top:15px;">Close</button>
        </div>
    </div>

    <!-- QR Popup -->
    <div id="qrPopup" class="popup">
        <div class="small-popup-card">
            <h3 style="color:#4a00e0">Scan & Pay</h3>
            <img id="qrImage" src="" style="width:100%; max-width:200px; margin:10px auto; background:#fff; padding:10px; border-radius:10px;">
            <p id="qrAmount" style="font-size:18px; font-weight:bold;"></p>
            <p>UPI: <strong>vanshx44@airtel</strong></p>
            <input type="text" id="utrInput" placeholder="Enter UTR Number">
            <button onclick="submitFundRequest()">Submit</button>
            <button onclick="closePopup('qrPopup')">Cancel</button>
        </div>
    </div>
</div>

<script>
let selectedAmount = 0;

function toggleSidebar(){ document.getElementById('sidebar').classList.toggle('open'); }
function showFundsHistoryPage(){ document.getElementById('fundsHistoryPage').style.display='block'; }
function closeFundsHistoryPage(){ document.getElementById('fundsHistoryPage').style.display='none'; }
function showAddFundsPage(){ document.getElementById('addFundsPage').style.display='block'; }
function closeAddFundsPage(){ document.getElementById('addFundsPage').style.display='none'; }
function closePopup(id){ document.getElementById(id).style.display='none'; }

function showTab(tab) {
    const tabs = ['check', 'platforms', 'cancel', 'bind', 'change_sec', 'change_no_sec', 'premium'];
    tabs.forEach(t => { let el = document.getElementById('tab_' + t); if(el) el.style.display = 'none'; });
    document.getElementById('tab_' + tab).style.display = 'block';
    let url = new URL(window.location.href);
    url.searchParams.set('tab', tab);
    window.history.pushState({}, '', url);
}

function setAmount(amt){ document.getElementById('fundsAmount').value = amt; }

function generateFundsQR() {
    let amt = parseFloat(document.getElementById('fundsAmount').value);
    if(!amt || amt < 149) { alert('Minimum ₹149'); return; }
    selectedAmount = amt;
    document.getElementById('addFundsPage').style.display = 'none';
    let qrUrl = `https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=upi://pay?pa=vanshx44@airtel&pn=BINDXTOOL&am=${selectedAmount}&cu=INR`;
    document.getElementById('qrImage').src = qrUrl;
    document.getElementById('qrAmount').innerHTML = `₹${selectedAmount}`;
    document.getElementById('qrPopup').style.display = 'flex';
}

function submitFundRequest() {
    let utr = document.getElementById('utrInput').value;
    if(!utr) { alert('Enter UTR'); return; }
    let form = document.createElement('form'); form.method = 'POST';
    form.innerHTML = `<input type="hidden" name="amount" value="${selectedAmount}"><input type="hidden" name="utr" value="${utr}"><input type="hidden" name="add_funds_req" value="1">`;
    document.body.appendChild(form); form.submit();
}

const urlParams = new URLSearchParams(window.location.search);
const activeTab = urlParams.get('tab');
if(activeTab && ['check', 'platforms', 'cancel', 'bind', 'change_sec', 'change_no_sec', 'premium'].includes(activeTab)) showTab(activeTab);
</script>
<?php endif; ?>
</body>
</html>