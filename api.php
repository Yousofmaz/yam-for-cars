<?php
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// إعدادات قاعدة البيانات الجديدة
$db_host = 'localhost';
$db_name = 'apex_auto_db';
$db_user = 'root';
$db_pass = '';

try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    echo json_encode(['status' => 'db_error', 'message' => 'فشل الاتصال بقاعدة البيانات']);
    exit;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';
$uploadDir = 'uploads/';
if (!file_exists($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// 1. جلب التقارير
if ($action === 'get_reports') {
    $stmt = $pdo->query("SELECT * FROM reports ORDER BY id ASC");
    $rows = $stmt->fetchAll();
    $formatted = [];
    foreach ($rows as $r) {
        $formatted[] = [
            'db_id' => $r['id'],
            'id' => $r['report_code'],
            'phone' => $r['phone'],
            'customerName' => $r['customer_name'],
            'carMileage' => $r['car_mileage'],
            'plateNumber' => $r['plate_number'],
            'car' => $r['car_full_name'],
            'pkg' => $r['package_name'],
            'recommendation' => $r['recommendation'],
            'result' => $r['result_status'],
            'notes' => $r['notes'],
            'damages' => json_decode($r['damages_json'], true) ?: [],
            'mechanical' => json_decode($r['mechanical_json'], true) ?: [],
            'images' => json_decode($r['images_json'], true) ?: [],
            'computerScanImage' => $r['computer_scan_image'],
            'date' => $r['report_date'],
            'timestamp' => (int)$r['created_at']
        ];
    }
    echo json_encode($formatted, JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. جلب تقرير محدد برقم التقرير أو الجوال
if ($action === 'get_report') {
    $id = isset($_GET['id']) ? trim($_GET['id']) : '';
    $stmt = $pdo->prepare("SELECT * FROM reports WHERE report_code = ? OR phone = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$id, $id]);
    $r = $stmt->fetch();
    if ($r) {
        echo json_encode([
            'status' => 'success',
            'report' => [
                'id' => $r['report_code'],
                'phone' => $r['phone'],
                'customerName' => $r['customer_name'],
                'carMileage' => $r['car_mileage'],
                'plateNumber' => $r['plate_number'],
                'car' => $r['car_full_name'],
                'pkg' => $r['package_name'],
                'recommendation' => $r['recommendation'],
                'result' => $r['result_status'],
                'notes' => $r['notes'],
                'damages' => json_decode($r['damages_json'], true) ?: [],
                'mechanical' => json_decode($r['mechanical_json'], true) ?: [],
                'images' => json_decode($r['images_json'], true) ?: [],
                'computerScanImage' => $r['computer_scan_image'],
                'date' => $r['report_date'],
                'timestamp' => (int)$r['created_at']
            ]
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['status' => 'not_found'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 3. حفظ تقرير جديد
if ($action === 'save_report') {
    $input = json_decode(file_get_contents('php://input'), true);
    if ($input) {
        $stmt = $pdo->prepare("INSERT INTO reports 
            (report_code, phone, customer_name, car_mileage, plate_number, car_full_name, package_name, recommendation, result_status, notes, damages_json, mechanical_json, images_json, computer_scan_image, report_date, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $input['id'],
            $input['phone'],
            $input['customerName'],
            $input['carMileage'] ?? '',
            $input['plateNumber'] ?? '',
            $input['car'],
            $input['pkg'] ?? 'الباقة الشاملة',
            $input['recommendation'] ?? '',
            $input['result'] ?? 'معتمد',
            $input['notes'] ?? '',
            json_encode($input['damages'] ?? [], JSON_UNESCAPED_UNICODE),
            json_encode($input['mechanical'] ?? [], JSON_UNESCAPED_UNICODE),
            json_encode($input['images'] ?? [], JSON_UNESCAPED_UNICODE),
            $input['computerScanImage'] ?? '',
            $input['date'] ?? date('Y-m-d'),
            $input['timestamp'] ?? (time() * 1000)
        ]);
        echo json_encode(['status' => 'success']);
    } else {
        echo json_encode(['status' => 'error']);
    }
    exit;
}

// 4. حذف تقرير
if ($action === 'delete_report') {
    $input = json_decode(file_get_contents('php://input'), true);
    $dbId = isset($input['db_id']) ? intval($input['db_id']) : 0;
    $stmt = $pdo->prepare("DELETE FROM reports WHERE id = ?");
    $stmt->execute([$dbId]);
    echo json_encode(['status' => 'success']);
    exit;
}

// 5. حذف التقارير الأقدم من 7 أيام
if ($action === 'delete_old_reports') {
    $cutoffMs = (time() - (7 * 24 * 60 * 60)) * 1000;
    $stmt = $pdo->prepare("DELETE FROM reports WHERE created_at <= ?");
    $stmt->execute([$cutoffMs]);
    echo json_encode(['status' => 'success', 'deletedCount' => $stmt->rowCount()]);
    exit;
}

// 6. رفع الصور
if ($action === 'upload_files') {
    $uploadedImages = [];
    $uploadedComputerScan = "";

    if (isset($_FILES['images'])) {
        $names = is_array($_FILES['images']['name']) ? $_FILES['images']['name'] : [$_FILES['images']['name']];
        $tmpNames = is_array($_FILES['images']['tmp_name']) ? $_FILES['images']['tmp_name'] : [$_FILES['images']['tmp_name']];
        $errors = is_array($_FILES['images']['error']) ? $_FILES['images']['error'] : [$_FILES['images']['error']];

        for ($i = 0; $i < count($names); $i++) {
            if ($errors[$i] === UPLOAD_ERR_OK) {
                $ext = pathinfo($names[$i], PATHINFO_EXTENSION);
                $newName = 'img_' . uniqid() . '_' . time() . '_' . $i . '.' . $ext;
                $targetPath = $uploadDir . $newName;
                if (move_uploaded_file($tmpNames[$i], $targetPath)) {
                    $uploadedImages[] = $targetPath;
                }
            }
        }
    }

    if (isset($_FILES['computer_scan']) && $_FILES['computer_scan']['error'] === UPLOAD_ERR_OK) {
        $ext = pathinfo($_FILES['computer_scan']['name'], PATHINFO_EXTENSION);
        $newName = 'scan_' . uniqid() . '_' . time() . '.' . $ext;
        $targetPath = $uploadDir . $newName;
        if (move_uploaded_file($_FILES['computer_scan']['tmp_name'], $targetPath)) {
            $uploadedComputerScan = $targetPath;
        }
    }

    echo json_encode([
        'status' => 'success',
        'images' => $uploadedImages,
        'computerScanImage' => $uploadedComputerScan
    ]);
    exit;
}

// 7. الحجوزات
if ($action === 'get_bookings') {
    $stmt = $pdo->query("SELECT id, booking_code AS code, customer_name AS name, phone, car_type AS car, package_name AS pkg, booking_date AS date, booking_time AS time FROM bookings ORDER BY id DESC");
    echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'save_booking') {
    $input = json_decode(file_get_contents('php://input'), true);
    if ($input) {
        $stmt = $pdo->prepare("INSERT INTO bookings (booking_code, customer_name, phone, car_type, package_name, booking_date, booking_time) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$input['code'], $input['name'], $input['phone'], $input['car'], $input['pkg'], $input['date'], $input['time']]);
        echo json_encode(['status' => 'success']);
    }
    exit;
}

if ($action === 'delete_booking') {
    $input = json_decode(file_get_contents('php://input'), true);
    $stmt = $pdo->prepare("DELETE FROM bookings WHERE id = ?");
    $stmt->execute([intval($input['id'])]);
    echo json_encode(['status' => 'success']);
    exit;
}

// 8. الباقات
if ($action === 'get_packages') {
    $stmt = $pdo->query("SELECT * FROM packages ORDER BY id ASC");
    $rows = $stmt->fetchAll();
    $res = [];
    foreach ($rows as $r) {
        $res[] = [
            'id' => $r['id'],
            'title' => $r['title'],
            'price' => $r['price'],
            'features' => json_decode($r['features_json'], true) ?: []
        ];
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'save_package') {
    $input = json_decode(file_get_contents('php://input'), true);
    if ($input) {
        $stmt = $pdo->prepare("INSERT INTO packages (title, price, features_json) VALUES (?, ?, ?)");
        $stmt->execute([$input['title'], $input['price'], json_encode($input['features'], JSON_UNESCAPED_UNICODE)]);
        echo json_encode(['status' => 'success']);
    }
    exit;
}

if ($action === 'delete_package') {
    $input = json_decode(file_get_contents('php://input'), true);
    $stmt = $pdo->prepare("DELETE FROM packages WHERE id = ?");
    $stmt->execute([intval($input['id'])]);
    echo json_encode(['status' => 'success']);
    exit;
}

// 9. الإعلانات
if ($action === 'get_ads') {
    $stmt = $pdo->query("SELECT id, title, price, link, description AS text, image FROM ads ORDER BY id DESC");
    echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'save_ad') {
    $input = json_decode(file_get_contents('php://input'), true);
    if ($input) {
        if (!empty($input['id'])) {
            $stmt = $pdo->prepare("UPDATE ads SET title=?, price=?, link=?, description=?, image=? WHERE id=?");
            $stmt->execute([$input['title'], $input['price'], $input['link'], $input['text'], $input['image'], intval($input['id'])]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO ads (title, price, link, description, image) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$input['title'], $input['price'], $input['link'], $input['text'], $input['image']]);
        }
        echo json_encode(['status' => 'success']);
    }
    exit;
}

if ($action === 'delete_ad') {
    $input = json_decode(file_get_contents('php://input'), true);
    $stmt = $pdo->prepare("DELETE FROM ads WHERE id = ?");
    $stmt->execute([intval($input['id'])]);
    echo json_encode(['status' => 'success']);
    exit;
}

echo json_encode(['status' => 'invalid_action']);
?>