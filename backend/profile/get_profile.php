<?php require_once __DIR__ . '/../cors.php';   // CORS + the browser's OPTIONS check (first, before anything else)
header('Content-Type: application/json');

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

include '../dbconn.php';
require_once '../vendor/autoload.php';
require '../env.php'; // Must define $secret_key

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

$response = ["success" => false];

// JWT Authentication
$headers = getallheaders();
$authHeader = $headers['Authorization'] ?? '';

if (!$authHeader || !str_starts_with($authHeader, 'Bearer ')) {
    echo json_encode(["success" => false, "message" => "Authorization token missing"]);
    exit;
}

$token = str_replace('Bearer ', '', $authHeader);
try {
    $decoded = JWT::decode($token, new Key($secret_key, 'HS256'));
    $user_id = $decoded->sub ?? null;

    if (!$user_id) {
        echo json_encode(["success" => false, "message" => "Invalid token (missing user_id)"]);
        exit;
    }
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => "Token error: " . $e->getMessage()]);
    exit;
}

$response = array('success' => false);

$sql = "SELECT  name, email, phone, profile_image, cover_image, gender, user_type, relationship, 
               food_preference, occupation, dob, permanent_address, ID_images, created_at, updated_at, 
               is_verified, is_active, is_property_added, is_kyc_verified,
               emergency_contact, emergency_contact_name, relation AS emergency_contact_relation,
               aadhaar_card,aadhar_number, aadhar_address, pan_card
        FROM USERS 
        WHERE user_id = ?";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    $response['message'] = 'Database error: ' . $conn->error;
    echo json_encode($response);
    exit;
}

$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

// Fetch promocode for the user (if any)
$promocode = null;
$promo_sql = "SELECT code FROM PROMOCODES WHERE user_id = ? LIMIT 1";
$promo_stmt = $conn->prepare($promo_sql);

if ($promo_stmt) {
    $promo_stmt->bind_param("i", $user_id);
    $promo_stmt->execute();
    $promo_result = $promo_stmt->get_result();
    if ($promo_result->num_rows > 0) {
        $promo_row = $promo_result->fetch_assoc();
        $promocode = $promo_row['code'];
    }
}

// Check if user exists
if ($result->num_rows > 0) {
    $user = $result->fetch_assoc();

    $base_url = "https://urneststay.in/";

    // Profile Image
    $user['profile_image'] = !empty($user['profile_image'])
        ? $base_url . ltrim($user['profile_image'], '/')
        : "";
        // Cover Image
$user['cover_image'] = !empty($user['cover_image'])
    ? $base_url . ltrim($user['cover_image'], '/')
    : "";

    // Aadhaar Card
    $user['aadhaar_card'] = !empty($user['aadhaar_card'])
        ? $base_url . ltrim($user['aadhaar_card'], '/')
        : "";

    // PAN Card
    $user['pan_card'] = !empty($user['pan_card'])
        ? $base_url . ltrim($user['pan_card'], '/')
        : "";

    // ID Images
    $user['ID_images'] = !empty($user['ID_images'])
        ? $base_url . ltrim($user['ID_images'], '/')
        : "";

    $response['success'] = true;
    $response['data'] = array_merge($user, [
        "promocode" => $promocode
    ]);
} else {
    $response['message'] = 'User not found';
}

echo json_encode($response);
?>