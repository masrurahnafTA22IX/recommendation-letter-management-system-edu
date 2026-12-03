<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function inputData(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '{}', true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function requireCsrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';
    if (!$sent || !$known || !hash_equals($known, $sent)) {
        respond(['ok' => false, 'message' => 'Your session token expired. Refresh the page and try again.'], 419);
    }
}

function publicUser(array $user): array
{
    return [
        'id' => (int)$user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'role' => $user['role'],
        'studentId' => $user['student_id'] ?? '',
        'department' => $user['department'] ?? '',
        'designation' => $user['designation'] ?? '',
        'status' => $user['status'] ?? 'active',
    ];
}

function currentUser(): ?array
{
    if (empty($_SESSION['user_id'])) return null;
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user || $user['status'] !== 'active') {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }
    return $user;
}

function requireUser(): array
{
    $user = currentUser();
    if (!$user) respond(['ok' => false, 'message' => 'Please sign in to continue.'], 401);
    return $user;
}

function requireRole(string $role): array
{
    $user = requireUser();
    if ($user['role'] !== $role) respond(['ok' => false, 'message' => 'You do not have permission to perform this action.'], 403);
    return $user;
}

function requestRows(string $where = '', array $params = []): array
{
    $sql = "SELECT r.*, f.name AS faculty_name, f.email AS faculty_email,
                   f.department AS faculty_department, f.designation AS faculty_designation,
                   cv.original_name AS cv_original_name, cv.version_no AS cv_version_no
            FROM recommendation_requests r
            INNER JOIN users f ON f.id = r.faculty_user_id
            LEFT JOIN student_cv_versions cv ON cv.id = r.student_cv_version_id";
    if ($where !== '') $sql .= ' WHERE ' . $where;
    $sql .= ' ORDER BY r.submitted_at DESC, r.id DESC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function requestByCode(string $code): ?array
{
    $rows = requestRows('r.request_code = ?', [$code]);
    return $rows[0] ?? null;
}

function canAccessRequest(array $user, array $request): bool
{
    if ($user['role'] === 'admin') return true;
    if ($user['role'] === 'faculty') return (int)$request['faculty_user_id'] === (int)$user['id'];
    return (int)($request['student_user_id'] ?? 0) === (int)$user['id'];
}

function requestPayload(array $r): array
{
    $meta = [];
    if (!empty($r['letter_meta'])) {
        $decoded = json_decode((string)$r['letter_meta'], true);
        if (is_array($decoded)) $meta = $decoded;
    }
    return [
        'id' => $r['request_code'],
        'studentName' => $r['student_name'],
        'studentId' => $r['student_id'],
        'studentEmail' => $r['student_email'],
        'department' => $r['department'],
        'facultyEmail' => $r['faculty_email'],
        'facultyName' => $r['faculty_name'],
        'facultyDepartment' => $r['faculty_department'],
        'facultyDesignation' => $r['faculty_designation'],
        'purpose' => $r['purpose'],
        'destination' => $r['destination'],
        'programme' => $r['programme'],
        'deadline' => $r['deadline'],
        'notes' => $r['notes'] ?? '',
        'documentName' => $r['document_original_name'] ?? '',
        'hasDocument' => !empty($r['document_stored_name']),
        'cvName' => $r['cv_original_name'] ?? '',
        'cvVersion' => isset($r['cv_version_no']) ? (int)$r['cv_version_no'] : null,
        'hasCv' => !empty($r['student_cv_version_id']) && !empty($r['cv_original_name']),
        'status' => $r['status'],
        'submittedAt' => $r['submitted_at'],
        'letterContent' => $r['letter_content'] ?? '',
        'letterMeta' => $meta,
    ];
}

function requireValidString(array $data, string $key, int $max, string $label): string
{
    $value = trim((string)($data[$key] ?? ''));
    if ($value === '' || strlen($value) > $max) {
        respond(['ok' => false, 'message' => $label . ' is required and must be no more than ' . $max . ' characters.'], 422);
    }
    return $value;
}

function currentStudentCv(int $studentId): ?array
{
    $stmt = db()->prepare('SELECT * FROM student_cv_versions WHERE student_user_id = ? AND is_current = 1 ORDER BY version_no DESC, id DESC LIMIT 1');
    $stmt->execute([$studentId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function storeUploadedFile(array $file, string $directory, array $allowedExtensions, array $allowedMimes, int $maxBytes, string $label, bool $image = false): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        respond(['ok' => false, 'message' => $label . ' upload failed.'], 422);
    }
    if ((int)($file['size'] ?? 0) < 1 || (int)$file['size'] > $maxBytes) {
        respond(['ok' => false, 'message' => $label . ' must be smaller than ' . (int)($maxBytes / 1024 / 1024) . ' MB.'], 422);
    }
    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
        respond(['ok' => false, 'message' => 'Unsupported ' . strtolower($label) . ' format.'], 422);
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file((string)$file['tmp_name']) ?: 'application/octet-stream';
    if (!in_array($mime, $allowedMimes, true)) {
        respond(['ok' => false, 'message' => 'The uploaded ' . strtolower($label) . ' file type is not supported.'], 422);
    }
    if ($image) {
        $imageMimeByExtension = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (($imageMimeByExtension[$extension] ?? '') !== $mime) {
            respond(['ok' => false, 'message' => 'The photo extension does not match its actual image format.'], 422);
        }
    }
    if ($image && @getimagesize((string)$file['tmp_name']) === false) {
        respond(['ok' => false, 'message' => 'The profile photo is not a valid image.'], 422);
    }
    if (!is_dir($directory) && !mkdir($directory, 0750, true)) {
        respond(['ok' => false, 'message' => 'The upload directory is not available.'], 500);
    }
    $storedName = bin2hex(random_bytes(18)) . '.' . $extension;
    if (!move_uploaded_file((string)$file['tmp_name'], rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $storedName)) {
        respond(['ok' => false, 'message' => 'Could not save the uploaded file.'], 500);
    }
    return [
        'original_name' => basename((string)$file['name']),
        'stored_name' => $storedName,
        'mime' => $mime,
        'size' => (int)$file['size'],
    ];
}

function developerPayload(array $developer): array
{
    return [
        'id' => (int)$developer['id'],
        'name' => $developer['name'],
        'studentId' => $developer['student_id'] ?? '',
        'projectRole' => $developer['project_role'],
        'photoUrl' => 'assets/images/developers/' . rawurlencode((string)$developer['photo_filename']),
        'photoPosition' => $developer['photo_position'] ?: '50% 35%',
        'displayOrder' => (int)$developer['display_order'],
        'isActive' => (bool)$developer['is_active'],
    ];
}

function streamDownload(string $path, string $mime, string $originalName): void
{
    if (!is_file($path)) {
        http_response_code(404);
        exit('File not found.');
    }
    $safeName = str_replace(["\r", "\n", '"'], '', basename($originalName));
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $safeName) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    switch ($action) {
        case 'csrf':
            if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            respond(['ok' => true, 'token' => $_SESSION['csrf_token']]);

        case 'login': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $data = inputData();
            $email = strtolower(trim((string)($data['email'] ?? '')));
            $password = (string)($data['password'] ?? '');
            $role = (string)($data['role'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || !in_array($role, ['student','faculty','admin'], true)) {
                respond(['ok' => false, 'message' => 'Enter a valid email, password and account role.'], 422);
            }
            $stmt = db()->prepare('SELECT * FROM users WHERE email = ? AND role = ? LIMIT 1');
            $stmt->execute([$email, $role]);
            $user = $stmt->fetch();
            if ($user && $user['role'] === 'faculty' && $user['status'] === 'pending' && password_verify($password, $user['password_hash'])) {
                respond(['ok' => false, 'message' => 'Your faculty registration is waiting for administrator approval. You will be able to sign in after it is approved.'], 403);
            }
            if (!$user || $user['status'] !== 'active' || !password_verify($password, $user['password_hash'])) {
                respond(['ok' => false, 'message' => 'The email, password or selected role is incorrect, or the account is not active.'], 401);
            }
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            respond(['ok' => true, 'user' => publicUser($user), 'token' => $_SESSION['csrf_token']]);
        }

        case 'logout':
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool)$params['secure'], (bool)$params['httponly']);
            }
            session_destroy();
            respond(['ok' => true]);

        case 'me': {
            $user = requireUser();
            respond(['ok' => true, 'user' => publicUser($user)]);
        }

        case 'register': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $data = inputData();
            $name = requireValidString($data, 'name', 150, 'Full name');
            $studentId = requireValidString($data, 'studentId', 60, 'Student ID');
            $department = requireValidString($data, 'department', 150, 'Department');
            $email = strtolower(requireValidString($data, 'email', 190, 'Email'));
            $password = (string)($data['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['ok' => false, 'message' => 'Enter a valid email address.'], 422);
            if (strlen($password) < 8) respond(['ok' => false, 'message' => 'Password must contain at least 8 characters.'], 422);
            $stmt = db()->prepare('INSERT INTO users (name,email,password_hash,role,student_id,department,status) VALUES (?,?,?,?,?,?,\'active\')');
            try {
                $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), 'student', $studentId, $department]);
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') respond(['ok' => false, 'message' => 'That email address or student ID is already registered.'], 409);
                throw $e;
            }
            $id = (int)db()->lastInsertId();
            session_regenerate_id(true);
            $_SESSION['user_id'] = $id;
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([$id]);
            respond(['ok' => true, 'user' => publicUser($stmt->fetch()), 'token' => $_SESSION['csrf_token']]);
        }

        case 'faculty-register': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $data = inputData();
            $name = requireValidString($data, 'name', 150, 'Full name');
            $email = strtolower(requireValidString($data, 'email', 190, 'Email'));
            $department = requireValidString($data, 'department', 150, 'Department');
            $designation = requireValidString($data, 'designation', 120, 'Designation');
            $password = (string)($data['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['ok' => false, 'message' => 'Enter a valid email address.'], 422);
            if (strlen($password) < 8) respond(['ok' => false, 'message' => 'Password must contain at least 8 characters.'], 422);
            try {
                $stmt = db()->prepare("INSERT INTO users (name,email,password_hash,role,student_id,department,designation,status) VALUES (?,?,?,'faculty',NULL,?,?, 'pending')");
                $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $department, $designation]);
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') respond(['ok' => false, 'message' => 'This email address is already registered.'], 409);
                throw $e;
            }
            respond(['ok' => true, 'message' => 'Your faculty registration has been submitted. An administrator must approve it before you can sign in.']);
        }

        case 'developers': {
            $stmt = db()->query('SELECT * FROM developers WHERE is_active = 1 ORDER BY display_order ASC, id ASC');
            respond(['ok' => true, 'developers' => array_map('developerPayload', $stmt->fetchAll())]);
        }

        case 'student-cv': {
            $student = requireRole('student');
            $cv = currentStudentCv((int)$student['id']);
            $countStmt = db()->prepare('SELECT COUNT(*) FROM student_cv_versions WHERE student_user_id = ?');
            $countStmt->execute([(int)$student['id']]);
            respond(['ok' => true, 'cv' => $cv ? [
                'name' => $cv['original_name'], 'version' => (int)$cv['version_no'],
                'uploadedAt' => $cv['uploaded_at'], 'size' => (int)$cv['file_size'],
                'downloadUrl' => 'api/index.php?action=download-my-cv'
            ] : null, 'versions' => (int)$countStmt->fetchColumn()]);
        }

        case 'student-cv-upload': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $student = requireRole('student');
            if (!isset($_FILES['cv']) || ($_FILES['cv']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                respond(['ok' => false, 'message' => 'Choose a CV file before uploading.'], 422);
            }
            $upload = storeUploadedFile(
                $_FILES['cv'], dirname(__DIR__) . '/uploads/cv',
                ['pdf', 'doc', 'docx'],
                ['application/pdf', 'application/msword', 'application/x-ole-storage', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
                5 * 1024 * 1024, 'CV'
            );
            $pdo = db();
            try {
                $pdo->beginTransaction();
                $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([(int)$student['id']]);
                $versionStmt = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM student_cv_versions WHERE student_user_id = ?');
                $versionStmt->execute([(int)$student['id']]);
                $version = (int)$versionStmt->fetchColumn();
                $pdo->prepare('UPDATE student_cv_versions SET is_current = 0 WHERE student_user_id = ? AND is_current = 1')->execute([(int)$student['id']]);
                $insert = $pdo->prepare('INSERT INTO student_cv_versions (student_user_id, version_no, original_name, stored_name, mime_type, file_size, is_current) VALUES (?,?,?,?,?,?,1)');
                $insert->execute([(int)$student['id'], $version, $upload['original_name'], $upload['stored_name'], $upload['mime'], $upload['size']]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                @unlink(dirname(__DIR__) . '/uploads/cv/' . $upload['stored_name']);
                throw $e;
            }
            respond(['ok' => true, 'message' => 'Your CV has been uploaded. New requests will use this version; earlier requests keep their original CV version.']);
        }

        case 'faculty': {
            $student = requireRole('student');
            $stmt = db()->query("SELECT id,name,email,department,designation FROM users WHERE role='faculty' AND status='active' ORDER BY name");
            respond(['ok' => true, 'faculty' => $stmt->fetchAll()]);
        }

        case 'requests': {
            $user = requireUser();
            if ($user['role'] === 'student') {
                $rows = requestRows('r.student_user_id = ?', [(int)$user['id']]);
            } elseif ($user['role'] === 'faculty') {
                $rows = requestRows('r.faculty_user_id = ?', [(int)$user['id']]);
            } else {
                $rows = requestRows();
            }
            respond(['ok' => true, 'requests' => array_map('requestPayload', $rows)]);
        }

        case 'request-detail': {
            $user = requireUser();
            $code = trim((string)($_GET['id'] ?? ''));
            $request = $code !== '' ? requestByCode($code) : null;
            if (!$request || !canAccessRequest($user, $request)) respond(['ok' => false, 'message' => 'This request is not available to your account.'], 404);
            respond(['ok' => true, 'request' => requestPayload($request)]);
        }

        case 'request-create': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $student = requireRole('student');
            $data = inputData();
            $facultyId = (int)($data['facultyId'] ?? 0);
            $stmt = db()->prepare("SELECT id FROM users WHERE id=? AND role='faculty' AND status='active'");
            $stmt->execute([$facultyId]);
            if (!$stmt->fetch()) respond(['ok' => false, 'message' => 'Select an active faculty member.'], 422);
            $purpose = requireValidString($data, 'purpose', 100, 'Purpose');
            $destination = requireValidString($data, 'destination', 255, 'University / organization');
            $deadline = (string)($data['deadline'] ?? '');
            $date = DateTime::createFromFormat('Y-m-d', $deadline);
            if (!$date || $date->format('Y-m-d') !== $deadline) respond(['ok' => false, 'message' => 'Enter a valid application deadline.'], 422);
            if ($deadline < date('Y-m-d')) respond(['ok' => false, 'message' => 'The application deadline cannot be in the past.'], 422);
            $programme = trim((string)($data['programme'] ?? ''));
            $notes = trim((string)($data['notes'] ?? ''));
            if (strlen($programme) > 255 || strlen($notes) > 5000) respond(['ok' => false, 'message' => 'Programme or notes are too long.'], 422);

            $originalName = null; $storedName = null; $mime = null;
            if (isset($_FILES['document']) && $_FILES['document']['error'] !== UPLOAD_ERR_NO_FILE) {
                $file = $_FILES['document'];
                if ($file['error'] !== UPLOAD_ERR_OK) respond(['ok' => false, 'message' => 'The supporting document could not be uploaded.'], 422);
                if ($file['size'] > 5 * 1024 * 1024) respond(['ok' => false, 'message' => 'Supporting documents must be 5 MB or smaller.'], 422);
                $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                if (!in_array($extension, ['pdf','doc','docx'], true)) respond(['ok' => false, 'message' => 'Only PDF, DOC and DOCX files are accepted.'], 422);
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($file['tmp_name']) ?: 'application/octet-stream';
                $allowedMimes = ['application/pdf','application/msword','application/x-ole-storage','application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'];
                if (!in_array($mime, $allowedMimes, true)) respond(['ok' => false, 'message' => 'The uploaded file type is not supported.'], 422);
                $uploadDir = dirname(__DIR__) . '/uploads';
                if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true)) respond(['ok' => false, 'message' => 'Upload directory is not available.'], 500);
                $storedName = bin2hex(random_bytes(18)) . '.' . $extension;
                if (!move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $storedName)) respond(['ok' => false, 'message' => 'Could not save the supporting document.'], 500);
                $originalName = basename((string)$file['name']);
            }

            $cv = currentStudentCv((int)$student['id']);
            $cvVersionId = $cv ? (int)$cv['id'] : null;
            $requestCode = 'REQ-' . strtoupper(bin2hex(random_bytes(4)));
            try {
                $stmt = db()->prepare("INSERT INTO recommendation_requests
                    (request_code,student_user_id,student_cv_version_id,faculty_user_id,student_name,student_id,student_email,department,purpose,destination,programme,deadline,notes,document_original_name,document_stored_name,document_mime,status)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'Pending')");
                $stmt->execute([$requestCode,(int)$student['id'],$cvVersionId,$facultyId,$student['name'],$student['student_id'],$student['email'],$student['department'],$purpose,$destination,$programme,$deadline,$notes,$originalName,$storedName,$mime]);
            } catch (Throwable $e) {
                if ($storedName) @unlink(dirname(__DIR__) . '/uploads/' . $storedName);
                throw $e;
            }
            respond(['ok' => true, 'message' => 'Your recommendation request has been submitted.', 'id' => $requestCode, 'cvAttached' => $cvVersionId !== null]);
        }

        case 'request-status': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $faculty = requireRole('faculty');
            $data = inputData();
            $code = trim((string)($data['id'] ?? ''));
            $status = (string)($data['status'] ?? '');
            if (!in_array($status, ['Approved','Rejected'], true)) respond(['ok' => false, 'message' => 'Invalid request status.'], 422);
            $request = $code !== '' ? requestByCode($code) : null;
            if (!$request || (int)$request['faculty_user_id'] !== (int)$faculty['id']) respond(['ok' => false, 'message' => 'Request not found for this faculty account.'], 404);
            if ($request['status'] !== 'Pending') respond(['ok' => false, 'message' => 'Only pending requests can be approved or rejected.'], 409);
            $stmt = db()->prepare('UPDATE recommendation_requests SET status=? WHERE id=?');
            $stmt->execute([$status,(int)$request['id']]);
            respond(['ok' => true, 'message' => 'Request ' . strtolower($status) . ' successfully.']);
        }

        case 'letter-save': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf();
            $faculty = requireRole('faculty');
            $data = inputData();
            $code = trim((string)($data['id'] ?? ''));
            $content = trim((string)($data['content'] ?? ''));
            $meta = $data['meta'] ?? [];
            if (!is_array($meta)) $meta = [];
            if ($content === '' || strlen($content) > 30000) respond(['ok' => false, 'message' => 'Letter content is required and must be under 30,000 characters.'], 422);
            $request = $code !== '' ? requestByCode($code) : null;
            if (!$request || (int)$request['faculty_user_id'] !== (int)$faculty['id']) respond(['ok' => false, 'message' => 'Request not found for this faculty account.'], 404);
            if (!in_array($request['status'], ['Approved','Letter drafted'], true)) respond(['ok' => false, 'message' => 'Approve the request before preparing its recommendation letter.'], 409);
            $university = trim((string)($meta['university'] ?? 'East Delta University, Chattogram'));
            if ($university === '') $university = 'East Delta University, Chattogram';
            if (strlen($university) > 255) respond(['ok' => false, 'message' => 'University name must be 255 characters or fewer.'], 422);
            $cleanMeta = [
                'name' => trim((string)($meta['name'] ?? $faculty['name'])),
                'designation' => trim((string)($meta['designation'] ?? $faculty['designation'] ?? 'Faculty Member')),
                'department' => trim((string)($meta['department'] ?? $faculty['department'])),
                'university' => $university,
                'email' => $faculty['email'],
            ];
            $stmt = db()->prepare("UPDATE recommendation_requests SET letter_content=?,letter_meta=?,status='Letter drafted' WHERE id=?");
            $stmt->execute([$content,json_encode($cleanMeta, JSON_UNESCAPED_UNICODE), (int)$request['id']]);
            respond(['ok' => true, 'message' => 'Letter draft saved successfully.']);
        }

        case 'admin-overview': {
            requireRole('admin');
            $pdo = db();
            $counts = [
                'users' => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
                'students' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='student'")->fetchColumn(),
                'pending' => (int)$pdo->query("SELECT COUNT(*) FROM recommendation_requests WHERE status='Pending'")->fetchColumn(),
                'drafted' => (int)$pdo->query("SELECT COUNT(*) FROM recommendation_requests WHERE status='Letter drafted'")->fetchColumn(),
                'pendingFaculty' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='faculty' AND status='pending'")->fetchColumn(),
            ];
            $rows = requestRows();
            $users = $pdo->query('SELECT * FROM users ORDER BY created_at DESC,id DESC')->fetchAll();
            $pendingFaculty = $pdo->query("SELECT id,name,email,department,designation,created_at FROM users WHERE role='faculty' AND status='pending' ORDER BY created_at ASC,id ASC")->fetchAll();
            $developers = $pdo->query('SELECT * FROM developers ORDER BY display_order ASC,id ASC')->fetchAll();
            respond(['ok' => true, 'counts' => $counts, 'requests' => array_map('requestPayload', $rows), 'users' => array_map('publicUser', $users), 'pendingFaculty' => $pendingFaculty, 'developers' => array_map('developerPayload', $developers)]);
        }

        case 'admin-faculty-review': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); requireRole('admin');
            $data = inputData();
            $id = (int)($data['id'] ?? 0);
            $decision = (string)($data['decision'] ?? '');
            if ($id < 1 || !in_array($decision, ['approve', 'reject'], true)) respond(['ok' => false, 'message' => 'Choose a valid faculty application decision.'], 422);
            $lookup = db()->prepare("SELECT id FROM users WHERE id=? AND role='faculty' AND status='pending'");
            $lookup->execute([$id]);
            if (!$lookup->fetch()) respond(['ok' => false, 'message' => 'This pending faculty application was not found.'], 404);
            $newStatus = $decision === 'approve' ? 'active' : 'rejected';
            db()->prepare('UPDATE users SET status=? WHERE id=?')->execute([$newStatus, $id]);
            respond(['ok' => true, 'message' => $decision === 'approve' ? 'Faculty account approved and activated.' : 'Faculty application rejected.']);
        }

        case 'admin-user-create': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); requireRole('admin');
            $data = inputData();
            $name = requireValidString($data,'name',150,'Name');
            $email = strtolower(requireValidString($data,'email',190,'Email'));
            $role = (string)($data['role'] ?? '');
            $department = requireValidString($data,'department',150,'Department');
            $designation = trim((string)($data['designation'] ?? ''));
            $studentId = trim((string)($data['studentId'] ?? ''));
            $password = (string)($data['password'] ?? '');
            if (!filter_var($email,FILTER_VALIDATE_EMAIL)) respond(['ok'=>false,'message'=>'Enter a valid email address.'],422);
            if (!in_array($role,['student','faculty','admin'],true)) respond(['ok'=>false,'message'=>'Select a valid role.'],422);
            if (strlen($password)<8) respond(['ok'=>false,'message'=>'Temporary password must contain at least 8 characters.'],422);
            if ($role==='student' && $studentId==='') respond(['ok'=>false,'message'=>'Student ID is required for student accounts.'],422);
            if ($role!=='student') $studentId='';
            try {
                $stmt=db()->prepare('INSERT INTO users (name,email,password_hash,role,student_id,department,designation,status) VALUES (?,?,?,?,?,?,?,\'active\')');
                $stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$role,$studentId ?: null,$department,$designation ?: null]);
            } catch(PDOException $e) {
                if ((string)$e->getCode()==='23000') respond(['ok'=>false,'message'=>'That email address or student ID is already in use.'],409);
                throw $e;
            }
            respond(['ok'=>true,'message'=>'User account created successfully.']);
        }

        case 'admin-user-update': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); $admin=requireRole('admin');
            $data=inputData(); $id=(int)($data['id']??0);
            if ($id<1 || $id===(int)$admin['id']) respond(['ok'=>false,'message'=>'Your own administrator account cannot be edited here.'],422);
            $name=requireValidString($data,'name',150,'Name');
            $email=strtolower(requireValidString($data,'email',190,'Email'));
            $role=(string)($data['role']??'');
            $department=requireValidString($data,'department',150,'Department');
            $designation=trim((string)($data['designation']??''));
            $studentId=trim((string)($data['studentId']??''));
            $password=(string)($data['password']??'');
            if (!filter_var($email,FILTER_VALIDATE_EMAIL)) respond(['ok'=>false,'message'=>'Enter a valid email address.'],422);
            if (!in_array($role,['student','faculty','admin'],true)) respond(['ok'=>false,'message'=>'Select a valid role.'],422);
            if ($role==='student' && $studentId==='') respond(['ok'=>false,'message'=>'Student ID is required for student accounts.'],422);
            if ($role!=='student') $studentId='';
            $stmt=db()->prepare('SELECT * FROM users WHERE id=?'); $stmt->execute([$id]); $existing=$stmt->fetch();
            if (!$existing) respond(['ok'=>false,'message'=>'User not found.'],404);
            if ($existing['role'] !== $role) {
                $check=db()->prepare('SELECT COUNT(*) FROM recommendation_requests WHERE faculty_user_id=? OR student_user_id=?');
                $check->execute([$id,$id]);
                if ((int)$check->fetchColumn()>0) respond(['ok'=>false,'message'=>'This account is linked to existing recommendation requests. Its role cannot be changed.'],409);
                if ($existing['role'] === 'student') {
                    $cvCheck=db()->prepare('SELECT COUNT(*) FROM student_cv_versions WHERE student_user_id=?');
                    $cvCheck->execute([$id]);
                    if ((int)$cvCheck->fetchColumn()>0) respond(['ok'=>false,'message'=>'This student account has CV version history. Its role cannot be changed.'],409);
                }
            }
            $sql='UPDATE users SET name=?,email=?,role=?,student_id=?,department=?,designation=?';
            $params=[$name,$email,$role,$studentId ?: null,$department,$designation ?: null];
            if ($password!=='') {
                if (strlen($password)<8) respond(['ok'=>false,'message'=>'New password must contain at least 8 characters.'],422);
                $sql.=',password_hash=?'; $params[]=password_hash($password,PASSWORD_DEFAULT);
            }
            $sql.=' WHERE id=?'; $params[]=$id;
            try { $stmt=db()->prepare($sql); $stmt->execute($params); }
            catch(PDOException $e) { if ((string)$e->getCode()==='23000') respond(['ok'=>false,'message'=>'That email address or student ID is already in use.'],409); throw $e; }
            respond(['ok'=>true,'message'=>'User account updated successfully.']);
        }

        case 'admin-user-toggle': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); $admin=requireRole('admin'); $data=inputData(); $id=(int)($data['id']??0);
            if ($id<1 || $id===(int)$admin['id']) respond(['ok'=>false,'message'=>'You cannot deactivate your own administrator account.'],422);
            $lookup=db()->prepare('SELECT role,status FROM users WHERE id=?'); $lookup->execute([$id]); $target=$lookup->fetch();
            if (!$target) respond(['ok'=>false,'message'=>'User not found.'],404);
            if (!in_array($target['status'], ['active', 'inactive'], true)) respond(['ok'=>false,'message'=>'Pending or rejected faculty applications must be handled in the Faculty Applications panel.'],409);
            if ($target['role']==='faculty' && $target['status']==='active') {
                $pending=db()->prepare("SELECT COUNT(*) FROM recommendation_requests WHERE faculty_user_id=? AND status='Pending'");
                $pending->execute([$id]);
                if ((int)$pending->fetchColumn()>0) respond(['ok'=>false,'message'=>'This faculty member still has pending requests. Resolve those requests before deactivating the account.'],409);
            }
            $stmt=db()->prepare("UPDATE users SET status=IF(status='active','inactive','active') WHERE id=?"); $stmt->execute([$id]);
            respond(['ok'=>true,'message'=>'Account status updated.']);
        }

        case 'admin-user-delete': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); $admin=requireRole('admin'); $data=inputData(); $id=(int)($data['id']??0);
            if ($id<1 || $id===(int)$admin['id']) respond(['ok'=>false,'message'=>'Your own administrator account cannot be deleted.'],422);
            $stmt=db()->prepare('SELECT role FROM users WHERE id=?'); $stmt->execute([$id]); $target=$stmt->fetch();
            if (!$target) respond(['ok'=>false,'message'=>'User not found.'],404);
            if ($target['role']==='faculty') {
                $check=db()->prepare('SELECT COUNT(*) FROM recommendation_requests WHERE faculty_user_id=?'); $check->execute([$id]);
                if ((int)$check->fetchColumn()>0) respond(['ok'=>false,'message'=>'This faculty member has assigned requests. Deactivate the account instead of deleting it.'],409);
            }
            if ($target['role']==='student') {
                $check=db()->prepare('SELECT COUNT(*) FROM student_cv_versions WHERE student_user_id=?'); $check->execute([$id]);
                if ((int)$check->fetchColumn()>0) respond(['ok'=>false,'message'=>'This student has CV version history. Deactivate the account instead of deleting it so previous request attachments remain available.'],409);
            }
            $stmt=db()->prepare('DELETE FROM users WHERE id=?'); $stmt->execute([$id]);
            respond(['ok'=>true,'message'=>'User account deleted.']);
        }

        case 'admin-developer-save': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); requireRole('admin');
            $data = inputData();
            $id = (int)($data['id'] ?? 0);
            $name = requireValidString($data, 'name', 150, 'Developer name');
            $studentId = trim((string)($data['studentId'] ?? ''));
            $projectRole = requireValidString($data, 'projectRole', 255, 'Project role');
            $displayOrder = (int)($data['displayOrder'] ?? 1);
            $isActive = (string)($data['isActive'] ?? '1') === '1' ? 1 : 0;
            if (strlen($studentId) > 60 || $displayOrder < 1 || $displayOrder > 100) respond(['ok' => false, 'message' => 'Check the Student ID and display order.'], 422);
            $existing = null;
            if ($id > 0) {
                $stmt = db()->prepare('SELECT * FROM developers WHERE id=?'); $stmt->execute([$id]); $existing = $stmt->fetch();
                if (!$existing) respond(['ok' => false, 'message' => 'Developer profile not found.'], 404);
            }
            $newPhoto = null;
            if (isset($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $newPhoto = storeUploadedFile(
                    $_FILES['photo'], dirname(__DIR__) . '/assets/images/developers',
                    ['jpg', 'jpeg', 'png', 'webp'], ['image/jpeg', 'image/png', 'image/webp'],
                    5 * 1024 * 1024, 'Profile photo', true
                );
            } elseif (!$existing) {
                respond(['ok' => false, 'message' => 'Upload a profile photo for the new developer.'], 422);
            }
            $photoFilename = $newPhoto['stored_name'] ?? $existing['photo_filename'];
            $photoPosition = $existing['photo_position'] ?? '50% 35%';
            try {
                if ($existing) {
                    $stmt = db()->prepare('UPDATE developers SET name=?,student_id=?,project_role=?,photo_filename=?,photo_position=?,display_order=?,is_active=? WHERE id=?');
                    $stmt->execute([$name, $studentId ?: null, $projectRole, $photoFilename, $photoPosition, $displayOrder, $isActive, $id]);
                } else {
                    $stmt = db()->prepare('INSERT INTO developers (name,student_id,project_role,photo_filename,photo_position,display_order,is_active) VALUES (?,?,?,?,?,?,?)');
                    $stmt->execute([$name, $studentId ?: null, $projectRole, $photoFilename, $photoPosition, $displayOrder, $isActive]);
                }
            } catch (PDOException $e) {
                if ($newPhoto) @unlink(dirname(__DIR__) . '/assets/images/developers/' . $newPhoto['stored_name']);
                if ((string)$e->getCode() === '23000') respond(['ok' => false, 'message' => 'That Student ID is already assigned to another developer.'], 409);
                throw $e;
            }
            if ($newPhoto && $existing && !empty($existing['photo_filename'])) {
                $oldPath = dirname(__DIR__) . '/assets/images/developers/' . basename((string)$existing['photo_filename']);
                if (is_file($oldPath)) @unlink($oldPath);
            }
            respond(['ok' => true, 'message' => 'Developer profile saved.']);
        }

        case 'admin-developer-delete': {
            if ($method !== 'POST') respond(['ok' => false, 'message' => 'Method not allowed.'], 405);
            requireCsrf(); requireRole('admin');
            $data = inputData(); $id = (int)($data['id'] ?? 0);
            $stmt = db()->prepare('SELECT photo_filename FROM developers WHERE id=?'); $stmt->execute([$id]); $developer = $stmt->fetch();
            if (!$developer) respond(['ok' => false, 'message' => 'Developer profile not found.'], 404);
            db()->prepare('DELETE FROM developers WHERE id=?')->execute([$id]);
            $photoPath = dirname(__DIR__) . '/assets/images/developers/' . basename((string)$developer['photo_filename']);
            if (is_file($photoPath)) @unlink($photoPath);
            respond(['ok' => true, 'message' => 'Developer profile deleted.']);
        }

        case 'download-my-cv': {
            $student = requireRole('student');
            $cv = currentStudentCv((int)$student['id']);
            if (!$cv) { http_response_code(404); exit('No CV has been uploaded.'); }
            $path = dirname(__DIR__) . '/uploads/cv/' . basename((string)$cv['stored_name']);
            streamDownload($path, (string)$cv['mime_type'], (string)$cv['original_name']);
        }

        case 'download-request-cv': {
            $user = requireUser();
            $code = trim((string)($_GET['id'] ?? ''));
            $request = $code !== '' ? requestByCode($code) : null;
            if (!$request || !canAccessRequest($user, $request) || empty($request['student_cv_version_id'])) {
                http_response_code(404); exit('CV not found for this request.');
            }
            $stmt = db()->prepare('SELECT * FROM student_cv_versions WHERE id=?');
            $stmt->execute([(int)$request['student_cv_version_id']]); $cv = $stmt->fetch();
            if (!$cv) { http_response_code(404); exit('CV not found.'); }
            $path = dirname(__DIR__) . '/uploads/cv/' . basename((string)$cv['stored_name']);
            streamDownload($path, (string)$cv['mime_type'], (string)$cv['original_name']);
        }

        case 'download-document': {
            $user=requireUser();
            $code=trim((string)($_GET['id']??'')); $request=$code!==''?requestByCode($code):null;
            if (!$request || !canAccessRequest($user,$request) || empty($request['document_stored_name'])) {
                http_response_code(404); exit('Document not found.');
            }
            $path=dirname(__DIR__).'/uploads/'.basename((string)$request['document_stored_name']);
            streamDownload($path, (string)($request['document_mime'] ?: 'application/octet-stream'), (string)($request['document_original_name'] ?: 'supporting-document'));
        }

        default:
            respond(['ok'=>false,'message'=>'Unknown API action.'],404);
    }
} catch (Throwable $e) {
    error_log('[RLMS API] ' . $e->getMessage());
    if ($e instanceof PDOException && str_contains($e->getMessage(), 'Unknown database')) {
        respond(['ok'=>false,'message'=>'Database not found. Import database.sql in phpMyAdmin first.'],500);
    }
    if ($e instanceof PDOException && str_contains($e->getMessage(), 'Access denied')) {
        respond(['ok'=>false,'message'=>'MySQL connection was denied. Check config/database.php.'],500);
    }
    respond(['ok'=>false,'message'=>'A server error occurred. Check Apache error logs for details.'],500);
}
