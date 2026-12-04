<?php
$envFile = dirname(__DIR__) . '/.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $_ENV[trim($key)] = trim($value);
    }
}

function envValue(string $key, mixed $default = null): mixed {
    $value = $_ENV[$key] ?? getenv($key);
    return ($value === false || $value === null || $value === '') ? $default : $value;
}

function envBool(string $key, bool $default = false): bool {
    $value = envValue($key, null);
    if ($value === null) return $default;
    return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
}

function appEnv(): string {
    return strtolower((string)envValue('APP_ENV', 'local'));
}

function isProduction(): bool {
    return appEnv() === 'production';
}

define('DB_HOST', $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'db.xxxx.supabase.co');
define('DB_PORT', $_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: '5432');
define('DB_USER', $_ENV['DB_USER'] ?? getenv('DB_USER') ?: 'postgres');
define('DB_PASS', $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: '');
define('DB_NAME', $_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: 'postgres');

const IMAGE_BUCKET = 'kidlearn-images';
const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
const IMAGE_EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
// ไฟล์แนบบทเรียนอยู่คนละ bucket กับรูป เพราะ bucket รูปรับเฉพาะ MIME รูปภาพ ต้องสร้างด้วย api/kidlearn_patch_lesson_files.sql
const LESSON_FILE_BUCKET = 'kidlearn-files';
const LESSON_FILE_MAX_BYTES = 10 * 1024 * 1024;
const LESSON_FILE_MAX_COUNT = 10;
const LESSON_FILE_EXTENSIONS = [
    'application/pdf' => 'pdf',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-powerpoint' => 'ppt',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'text/plain' => 'txt',
];
const STUDENT_IMPORT_MAX = 200;

header('Content-Type: application/json; charset=utf-8');
// รองรับทั้ง localhost และ 127.0.0.1
// CORS — รองรับทุก origin ที่เป็น localhost
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (empty($origin)) {
    // ไม่มี Origin header (same-origin request) — ไม่ต้องส่ง CORS header
} elseif (
    str_contains($origin, 'localhost') ||
    str_contains($origin, '127.0.0.1') ||
    preg_match('/^https?:\/\/localhost(:\d+)?$/', $origin)
) {
    header("Access-Control-Allow-Origin: $origin");
}
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(200); exit; }

class DB {
    private static ?DB $i = null;
    private PDO $c;
    private ?PDOStatement $lastStmt = null;

    private function __construct() {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', DB_HOST, DB_PORT, DB_NAME);
        try {
            $this->c = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            error_log('[KidLearn DB connect] ' . $e->getMessage());
            self::fail(isProduction() ? 'Database connection failed' : 'DB error: ' . $e->getMessage());
        }
    }

    public static function get(): self { if (!self::$i) self::$i = new self(); return self::$i; }

    public function run(string $sql, array $p = [], string $t = ''): PDOStatement {
        try {
            $stmt = $this->c->prepare($sql);
            $stmt->execute($p ?: []);
            $this->lastStmt = $stmt;
            return $stmt;
        } catch (PDOException $e) {
            error_log('[KidLearn DB query] ' . $e->getMessage() . ' | SQL: ' . $sql);
            self::fail(isProduction() ? 'Database query failed' : 'Query error: ' . $e->getMessage() . ' | SQL: ' . $sql);
        }
    }

    public function all(string $sql, array $p = [], string $t = ''): array {
        return $this->run($sql, $p, $t)->fetchAll() ?: [];
    }

    public function one(string $sql, array $p = [], string $t = ''): ?array {
        $row = $this->run($sql, $p, $t)->fetch();
        return $row ?: null;
    }

    // DB::fail ภายใน $fn จะ exit ก่อน commit การเชื่อมต่อที่ปิดไปจึง rollback ให้เอง
    public function transaction(callable $fn): mixed {
        $this->c->beginTransaction();
        $result = $fn($this);
        $this->c->commit();
        return $result;
    }

    public function insertId(): int { return (int)$this->c->lastInsertId(); }
    public function affected(): int { return $this->lastStmt?->rowCount() ?? 0; }

    // rawQuery — ไม่ throw/exit เมื่อ error (ใช้กับ CALL SP)
    public function rawQuery(string $sql): bool {
        try {
            $this->c->exec($sql);
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    public static function ok(mixed $data = []): never {
        $payload = array_merge(['ok' => true], is_array($data) ? $data : ['data' => $data]);
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user'])) {
            $payload['csrf_token'] = csrfToken();
        }
        echo json_encode($payload,
            JSON_UNESCAPED_UNICODE); exit;
    }

    public static function fail(string $msg, int $code = 500): never {
        http_response_code($code);
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE); exit;
    }
}

if (session_status() === PHP_SESSION_NONE) {
    // session config มาจาก docker/php.ini
    // เปิด session
    $secureCookie = envBool('SESSION_COOKIE_SECURE', isProduction());
    session_set_cookie_params([
        'lifetime' => 86400,
        'path' => '/',
        'secure' => $secureCookie,
        'httponly' => true,
        'samesite' => isProduction() ? 'Strict' : 'Lax',
    ]);
    session_start();
}
function me(): ?array   { return $_SESSION['user'] ?? null; }
function myId(): int    { return (int)($_SESSION['user']['user_id'] ?? 0); }
function myRole(): string { return $_SESSION['user']['role'] ?? ''; }
function auth(): void   { if (!me()) DB::fail('Unauthorized', 401); }
function authRole(string ...$roles): void {
    auth();
    if (!in_array(myRole(), $roles, true)) DB::fail('Forbidden', 403);
}

function accountDateFilter(string $column): array {
    $range = (string)($_GET['date_range'] ?? 'all');
    $intervals = [
        '7d' => '7 days',
        '1m' => '1 month',
        '1y' => '1 year',
    ];
    if ($range === 'all') return ['', []];
    if (!isset($intervals[$range])) DB::fail('Invalid date range', 400);
    return [" AND $column >= NOW() - INTERVAL '{$intervals[$range]}' AND $column <= NOW()", []];
}

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function parseRequestBody(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') return [];
    $contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    $looksLikeJson = str_starts_with(ltrim($raw), '{') || str_starts_with(ltrim($raw), '[');
    if (!str_contains($contentType, 'application/json') && !$looksLikeJson) {
        return [];
    }
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        DB::fail('Invalid JSON request body', 400);
    }
    return $data;
}

function enforceRequestPolicy(string $action, array $body): void {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $postActions = [
        'login', 'logout', 'register', 'update_profile', 'change_password', 'request_password_otp',
        'auto_link', 'unlink_child',
        'create_plan',
        'admin_toggle_user', 'admin_delete_user', 'admin_reset_pass',
        'save_subject', 'toggle_subject', 'delete_subject',
        'forgot_password', 'reset_password',
        'officer_update_user', 'officer_delete_user', 'officer_create_staff', 'create_teacher_code', 'delete_teacher_code',
        'admin_create_staff', 'upload_image', 'upload_lesson_file','add_classroom', 'delete_classroom', 'choose_classroom',
        'save_teacher_assignments', 'add_teacher_room', 'remove_teacher_room', 'teacher_create_students',
        'save_teacher_game', 'delete_teacher_game', 'save_score', 'save_lesson', 'delete_lesson',
    ];
    if (in_array($action, $postActions, true) && $method !== 'POST') {
        DB::fail('Method not allowed', 405);
    }

    $csrfProtected = array_diff($postActions, ['login', 'register', 'forgot_password', 'reset_password']);
    if (!in_array($action, $csrfProtected, true)) return;

    auth();
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf_token'] ?? '');
    if (!is_string($sent) || !hash_equals(csrfToken(), $sent)) {
        DB::fail('Invalid CSRF token', 403);
    }
}

function tableColumnExists(string $table, string $column): bool {
    $row = DB::get()->one(
        "SELECT 1
         FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = ? AND column_name = ?
         LIMIT 1",
        [$table, $column]
    );

    return $row !== null;
}

function normalizeColumnDefinition(string $definition): string {
    $definition = preg_replace('/\s+AFTER\s+\w+/i', '', $definition);
    $definition = preg_replace('/\bMEDIUMTEXT\b/i', 'TEXT', $definition);
    $definition = preg_replace('/\bLONGTEXT\b/i', 'TEXT', $definition);
    $definition = preg_replace('/\bDATETIME\b/i', 'TIMESTAMPTZ', $definition);
    $definition = preg_replace('/\bTINYINT\b/i', 'SMALLINT', $definition);
    return trim((string)$definition);
}

function addColumnIfMissing(string $table, string $column, string $definition): void {
    if (tableColumnExists($table, $column)) return;
    $definition = normalizeColumnDefinition($definition);
    DB::get()->rawQuery("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS {$column} {$definition}");
}

function ensureAdvancedSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    // Schema is managed via kidlearn_supabase_schema.sql on Supabase.
    return;

    $db = DB::get();

    $schemaSql = [
        "CREATE TABLE IF NOT EXISTS student_mastery (
            mastery_id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            subject_id INT NOT NULL,
            skill_key VARCHAR(100) NOT NULL,
            skill_name VARCHAR(160) NOT NULL,
            mastery_score DECIMAL(5,2) NOT NULL DEFAULT 0,
            last_score DECIMAL(5,2) NOT NULL DEFAULT 0,
            attempts_count INT NOT NULL DEFAULT 0,
            weak_streak INT NOT NULL DEFAULT 0,
            strong_streak INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_mastery_skill (student_id, skill_key),
            KEY idx_mastery_student (student_id),
            CONSTRAINT fk_mastery_student FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE,
            CONSTRAINT fk_mastery_subject FOREIGN KEY (subject_id) REFERENCES subjects(subject_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS score_attempt_details (
            attempt_id INT AUTO_INCREMENT PRIMARY KEY,
            score_id INT NOT NULL,
            student_id INT NOT NULL,
            game_id INT NOT NULL,
            subject_id INT NOT NULL,
            skill_key VARCHAR(100) DEFAULT NULL,
            skill_name VARCHAR(160) DEFAULT NULL,
            question_key VARCHAR(80) DEFAULT NULL,
            prompt_text TEXT DEFAULT NULL,
            correct_answer TEXT DEFAULT NULL,
            student_answer TEXT DEFAULT NULL,
            is_correct TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_attempt_score (score_id),
            KEY idx_attempt_student (student_id),
            CONSTRAINT fk_attempt_score FOREIGN KEY (score_id) REFERENCES scores(score_id) ON DELETE CASCADE,
            CONSTRAINT fk_attempt_student FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE,
            CONSTRAINT fk_attempt_game FOREIGN KEY (game_id) REFERENCES games(game_id) ON DELETE CASCADE,
            CONSTRAINT fk_attempt_subject FOREIGN KEY (subject_id) REFERENCES subjects(subject_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS learning_plans (
            plan_id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            teacher_user_id INT NOT NULL,
            title VARCHAR(200) NOT NULL,
            description TEXT DEFAULT NULL,
            week_start DATE NOT NULL,
            due_at DATETIME DEFAULT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_plan_student (student_id),
            CONSTRAINT fk_plan_student FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE,
            CONSTRAINT fk_plan_teacher FOREIGN KEY (teacher_user_id) REFERENCES users(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS learning_plan_items (
            item_id INT AUTO_INCREMENT PRIMARY KEY,
            plan_id INT NOT NULL,
            game_id INT NOT NULL,
            lesson_no TINYINT UNSIGNED NOT NULL DEFAULT 1,
            target_score INT NOT NULL DEFAULT 80,
            sort_order INT NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_plan_items_plan (plan_id),
            CONSTRAINT fk_plan_item_plan FOREIGN KEY (plan_id) REFERENCES learning_plans(plan_id) ON DELETE CASCADE,
            CONSTRAINT fk_plan_item_game FOREIGN KEY (game_id) REFERENCES games(game_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS student_badges (
            badge_id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            badge_code VARCHAR(80) NOT NULL,
            badge_title VARCHAR(160) NOT NULL,
            description VARCHAR(255) DEFAULT NULL,
            awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            meta_json JSON DEFAULT NULL,
            UNIQUE KEY uq_student_badge (student_id, badge_code),
            KEY idx_badge_student (student_id),
            CONSTRAINT fk_badge_student FOREIGN KEY (student_id) REFERENCES students(student_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS audit_logs (
            audit_id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT DEFAULT NULL,
            actor_role VARCHAR(40) DEFAULT NULL,
            action_type VARCHAR(80) NOT NULL,
            entity_type VARCHAR(80) NOT NULL,
            entity_id VARCHAR(80) DEFAULT NULL,
            summary VARCHAR(255) DEFAULT NULL,
            meta_json JSON DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_audit_created (created_at),
            KEY idx_audit_user (user_id),
            CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS lesson_content_history (
            history_id INT AUTO_INCREMENT PRIMARY KEY,
            content_id INT NOT NULL,
            game_id INT NOT NULL,
            lesson_no TINYINT UNSIGNED NOT NULL DEFAULT 1,
            title VARCHAR(200) NOT NULL DEFAULT '',
            summary VARCHAR(500) DEFAULT NULL,
            body LONGTEXT DEFAULT NULL,
            read_time INT NOT NULL DEFAULT 5,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            version_no INT NOT NULL DEFAULT 1,
            snapshot_by INT DEFAULT NULL,
            snapshot_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_lesson_history_content (content_id),
            CONSTRAINT fk_lesson_history_content FOREIGN KEY (content_id) REFERENCES lesson_content(content_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];

    foreach ($schemaSql as $sql) {
        $db->rawQuery($sql);
    }

    addColumnIfMissing('lesson_content', 'status', "VARCHAR(20) NOT NULL DEFAULT 'published' AFTER read_time");
    addColumnIfMissing('lesson_content', 'version_no', "INT NOT NULL DEFAULT 1 AFTER status");
    addColumnIfMissing('lesson_content', 'updated_by', "INT DEFAULT NULL AFTER version_no");
    addColumnIfMissing('lesson_content', 'approved_by', "INT DEFAULT NULL AFTER updated_by");
    addColumnIfMissing('lesson_content', 'published_at', "DATETIME DEFAULT NULL AFTER approved_by");
    addColumnIfMissing('parent_notifications', 'event_key', "VARCHAR(80) DEFAULT NULL AFTER notif_type");
}

const CLASSROOM_GRADES = ['ป.1', 'ป.2', 'ป.3', 'ป.4', 'ป.5', 'ป.6'];

function ensureClassroomSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (tableColumnExists('students', 'classroom_id')) return;

    $db = DB::get();
    $db->rawQuery(
        "CREATE TABLE IF NOT EXISTS classrooms (
            classroom_id SERIAL PRIMARY KEY,
            grade        VARCHAR(20) NOT NULL CHECK (grade IN ('ป.1','ป.2','ป.3','ป.4','ป.5','ป.6')),
            room_no      SMALLINT    NOT NULL CHECK (room_no > 0),
            created_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            UNIQUE (grade, room_no)
        )"
    );
    $db->rawQuery(
        "INSERT INTO classrooms (grade, room_no)
         SELECT g, r FROM unnest(ARRAY['ป.1','ป.2','ป.3','ป.4','ป.5','ป.6']) AS g, generate_series(1, 3) AS r
         ON CONFLICT DO NOTHING"
    );
    $db->rawQuery("ALTER TABLE students ADD COLUMN IF NOT EXISTS classroom_id INT REFERENCES classrooms(classroom_id)");
}

function findClassroom(mixed $classroomId): array {
    ensureClassroomSchema();
    $room = DB::get()->one("SELECT classroom_id, grade, room_no FROM classrooms WHERE classroom_id=?",
        [(int)$classroomId], 'i');
    if (!$room) DB::fail('กรุณาเลือกห้องเรียน', 400);
    return $room;
}

// ย้ายห้องแล้วเลขที่เดิมใช้ไม่ได้ ต้องกำหนดใหม่ในห้องใหม่
function setStudentClassroom(int $userId, mixed $classroomId): void {
    $room = findClassroom($classroomId);
    DB::get()->run("UPDATE students SET student_no = CASE WHEN classroom_id = ? THEN student_no END,
                    classroom_id=?, grade=? WHERE user_id=?",
        [$room['classroom_id'], $room['classroom_id'], $room['grade'], $userId], 'iisi');
}

// เลขที่ว่างได้ (null) คืน false ถ้าไม่ใช่เลข 1-99
function parseStudentNo(mixed $raw): int|null|false {
    $raw = trim((string)($raw ?? ''));
    if ($raw === '') return null;
    return preg_match('/^\d{1,2}$/', $raw) && (int)$raw >= 1 ? (int)$raw : false;
}

function setStudentNo(int $studentId, mixed $raw): void {
    $no = parseStudentNo($raw);
    if ($no === false) DB::fail('เลขที่ต้องเป็นตัวเลข 1-99', 400);
    $db = DB::get();
    $st = $db->one("SELECT classroom_id FROM students WHERE student_id=?", [$studentId], 'i');
    if (!$st) DB::fail('ไม่พบนักเรียน', 404);
    if ($no !== null && $db->one("SELECT 1 FROM students WHERE classroom_id=? AND student_no=? AND student_id<>?",
        [$st['classroom_id'], $no, $studentId], 'iii'))
        DB::fail("เลขที่ $no มีนักเรียนคนอื่นในห้องนี้ใช้แล้ว", 409);
    $db->run("UPDATE students SET student_no=? WHERE student_id=?", [$no, $studentId], 'ii');
}

function handleSetStudentNo(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    $studentId = (int)($body['student_id'] ?? 0);
    if (!teacherCanSeeStudent($studentId)) DB::fail('ไม่มีสิทธิ์แก้ไขนักเรียนคนนี้', 403);
    setStudentNo($studentId, $body['student_no'] ?? null);
    logAudit('update', 'student_no', (string)$studentId, 'กำหนดเลขที่นักเรียน');
    DB::ok(['saved' => true]);
}

function handleChooseClassroom(): never {
    global $body;
    authRole('student');
    $room = findClassroom($body['classroom_id'] ?? 0);
    $db = DB::get();
    $db->run("UPDATE students SET classroom_id=?, grade=? WHERE user_id=? AND classroom_id IS NULL",
        [$room['classroom_id'], $room['grade'], myId()], 'isi');
    if (!$db->affected()) DB::fail('เลือกห้องเรียนไปแล้ว ติดต่อครูหรือเจ้าหน้าที่เพื่อเปลี่ยนห้อง', 409);
    DB::ok(['classroom' => $room]);
}

function handleClassrooms(): never {
    ensureClassroomSchema();
    DB::ok(['classrooms' => listClassrooms()]);
}

function listClassrooms(): array {
    return DB::get()->all("SELECT classroom_id, grade, room_no FROM classrooms ORDER BY grade, room_no");
}

// ทุกชั้นมีจำนวนห้องเท่ากัน: เติมทุกชั้นให้ถึงห้องถัดไปของชั้นที่มีห้องน้อยที่สุด
function handleAddClassroom(): never {
    authRole('admin');
    ensureClassroomSchema();
    $db = DB::get();
    $maxByGrade = array_column(
        $db->all("SELECT grade, MAX(room_no) AS m FROM classrooms GROUP BY grade"), 'm', 'grade');
    $roomNo = min(array_map(fn($g) => (int)($maxByGrade[$g] ?? 0), CLASSROOM_GRADES)) + 1;
    foreach (CLASSROOM_GRADES as $grade) {
        $db->run("INSERT INTO classrooms (grade, room_no) SELECT ?, n FROM generate_series(1, ?) AS n
                  ON CONFLICT DO NOTHING", [$grade, $roomNo], 'si');
    }
    logAudit('create', 'classroom', (string)$roomNo, "เพิ่มห้องที่ {$roomNo} ให้ทุกชั้น");
    DB::ok(['classrooms' => listClassrooms()]);
}

function handleDeleteClassroom(): never {
    authRole('admin');
    ensureClassroomSchema();
    $db = DB::get();
    $roomNo = (int)($db->one("SELECT MAX(room_no) AS m FROM classrooms")['m'] ?? 0);
    if ($roomNo <= 1) DB::fail('ต้องมีอย่างน้อย 1 ห้องในแต่ละชั้น', 400);
    $used = (int)$db->one(
        "SELECT COUNT(*) AS c FROM students s JOIN classrooms c ON c.classroom_id = s.classroom_id WHERE c.room_no=?",
        [$roomNo], 'i')['c'];
    if ($used) DB::fail("ลบไม่ได้ ยังมีนักเรียน {$used} คนอยู่ในห้องที่ {$roomNo} ให้ย้ายนักเรียนออกก่อน", 409);
    $db->run("DELETE FROM classrooms WHERE room_no=?", [$roomNo], 'i');
    logAudit('delete', 'classroom', (string)$roomNo, "ลบห้องที่ {$roomNo} ของทุกชั้น");
    DB::ok(['classrooms' => listClassrooms()]);
}

function ensureTeacherAssignmentSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    ensureClassroomSchema();
    if (tableColumnExists('teacher_assignments', 'classroom_id')) return;
    DB::get()->rawQuery(
        "CREATE TABLE IF NOT EXISTS teacher_assignments (
            assignment_id   SERIAL PRIMARY KEY,
            teacher_user_id INT NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
            classroom_id    INT NOT NULL REFERENCES classrooms(classroom_id) ON DELETE CASCADE,
            subject_id      INT REFERENCES subjects(subject_id) ON DELETE CASCADE,
            UNIQUE NULLS NOT DISTINCT (teacher_user_id, classroom_id, subject_id)
        )"
    );
}

// subject_id ว่าง = ครูประจำชั้น เห็นทุกวิชาของห้องนั้น; admin/officer ไม่ถูกจำกัด
function teacherScopeSql(string $classroomCol, ?string $subjectCol = null): string {
    if (myRole() !== 'teacher') return 'TRUE';
    ensureTeacherAssignmentSchema();
    $subject = $subjectCol ? " AND (ta.subject_id IS NULL OR ta.subject_id = {$subjectCol})" : '';
    return "EXISTS (SELECT 1 FROM teacher_assignments ta WHERE ta.teacher_user_id = " . myId()
        . " AND ta.classroom_id = {$classroomCol}{$subject})";
}

function teacherCanSeeStudent(int $studentId): bool {
    if (myRole() !== 'teacher') return true;
    return (bool)DB::get()->one(
        "SELECT 1 FROM students st WHERE st.student_id=? AND " . teacherScopeSql('st.classroom_id'),
        [$studentId], 'i');
}

function intArrayLiteral(mixed $values): string {
    $ints = is_array($values) ? array_filter(array_map('intval', $values), fn($v) => $v > 0) : [];
    return '{' . implode(',', array_unique($ints)) . '}';
}

function textArrayLiteral(array $values): string {
    return '{' . implode(',', array_map(fn($v) => '"' . addcslashes((string)$v, '"\\') . '"', $values)) . '}';
}

function handleTeacherAssignments(): never {
    authRole('teacher', 'admin', 'officer');
    ensureTeacherAssignmentSchema();
    $userId = myRole() === 'teacher' ? myId() : (int)($_GET['user_id'] ?? 0);
    DB::ok(['assignments' => DB::get()->all(
        "SELECT ta.classroom_id, ta.subject_id, c.grade, c.room_no, sub.name AS subject_name, sub.icon
         FROM teacher_assignments ta
         JOIN classrooms c ON c.classroom_id = ta.classroom_id
         LEFT JOIN subjects sub ON sub.subject_id = ta.subject_id
         WHERE ta.teacher_user_id=?
         ORDER BY c.grade, c.room_no, ta.subject_id NULLS FIRST",
        [$userId], 'i')]);
}

// ครูเลือกเองได้ครั้งแรกครั้งเดียว หลังจากนั้นเจ้าหน้าที่/แอดมินเป็นคนแก้
function handleSaveTeacherAssignments(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    ensureTeacherAssignmentSchema();
    $db = DB::get();
    $isTeacher = myRole() === 'teacher';
    $userId = $isTeacher ? myId() : (int)($body['user_id'] ?? 0);
    if (!$db->one("SELECT 1 FROM users WHERE user_id=? AND role='teacher'", [$userId], 'i'))
        DB::fail('ไม่พบบัญชีครู', 404);
    if ($isTeacher && $db->one("SELECT 1 FROM teacher_assignments WHERE teacher_user_id=?", [$userId], 'i'))
        DB::fail('เลือกห้องและวิชาไปแล้ว ติดต่อเจ้าหน้าที่เพื่อแก้ไข', 409);

    $homeroom = (int)($body['homeroom_classroom_id'] ?? 0);
    $rooms = intArrayLiteral($body['classroom_ids'] ?? []);
    $subjects = intArrayLiteral($body['subject_ids'] ?? []);
    if ($isTeacher && !$homeroom && ($rooms === '{}' || $subjects === '{}'))
        DB::fail('กรุณาเลือกห้องประจำชั้น หรือเลือกทั้งวิชาและห้องที่สอน', 400);

    $db->run("DELETE FROM teacher_assignments WHERE teacher_user_id=?", [$userId], 'i');
    $db->run(
        "INSERT INTO teacher_assignments (teacher_user_id, classroom_id, subject_id)
         SELECT ?::int, c.classroom_id, s.subject_id
         FROM classrooms c CROSS JOIN subjects s
         WHERE c.classroom_id = ANY(?::int[]) AND s.subject_id = ANY(?::int[])
         UNION
         SELECT ?::int, classroom_id, NULL::int FROM classrooms WHERE classroom_id=?",
        [$userId, $rooms, $subjects, $userId, $homeroom], 'issii');
    logAudit('update', 'teacher_assignments', (string)$userId, 'กำหนดห้องและวิชาที่สอน');
    DB::ok(['saved' => true]);
}

// ครูเพิ่ม/ลบห้องที่ตัวเองสอนทีละห้อง; subject_id ว่าง = ครูประจำชั้น
function handleTeacherRoom(bool $add): never {
    global $body;
    authRole('teacher');
    ensureTeacherAssignmentSchema();
    $db = DB::get();
    $room = findClassroom($body['classroom_id'] ?? 0);
    $subjectId = (int)($body['subject_id'] ?? 0) ?: null;
    if ($add) {
        if ($subjectId && !$db->one("SELECT 1 FROM subjects WHERE subject_id=?", [$subjectId], 'i'))
            DB::fail('ไม่พบวิชา', 404);
        $db->run("INSERT INTO teacher_assignments (teacher_user_id, classroom_id, subject_id)
                  SELECT ?::int, ?::int, ?::int WHERE NOT EXISTS (SELECT 1 FROM teacher_assignments
                  WHERE teacher_user_id=? AND classroom_id=? AND subject_id IS NOT DISTINCT FROM ?::int)",
            [myId(), $room['classroom_id'], $subjectId, myId(), $room['classroom_id'], $subjectId], 'iiiiii');
    } else {
        $db->run("DELETE FROM teacher_assignments WHERE teacher_user_id=? AND classroom_id=? AND subject_id IS NOT DISTINCT FROM ?::int",
            [myId(), $room['classroom_id'], $subjectId], 'iii');
    }
    logAudit($add ? 'create' : 'delete', 'teacher_assignments', (string)myId(),
        ($add ? 'เพิ่ม' : 'ลบ') . "ห้องที่สอน {$room['grade']}/{$room['room_no']}");
    DB::ok(['saved' => true]);
}

const ATTENTION_MIN_SCORE = 50;
const ATTENTION_INACTIVE_DAYS = 7;

function needsAttention(?string $avgScore, ?string $lastPlayed): bool {
    if ($avgScore === null || $lastPlayed === null) return true;
    return (float)$avgScore < ATTENTION_MIN_SCORE
        || strtotime($lastPlayed) < strtotime('-' . ATTENTION_INACTIVE_DAYS . ' days');
}

// การ์ด = (ห้อง, วิชา) ที่ครูสอน; subject_id ว่าง = ทุกวิชา (ครูประจำชั้น / เจ้าหน้าที่)
function teacherCardsSql(): string {
    if (myRole() === 'teacher')
        return "SELECT classroom_id, subject_id FROM teacher_assignments WHERE teacher_user_id = " . myId();
    return "SELECT classroom_id, NULL::int AS subject_id FROM classrooms";
}

function cardStudentRows(string $cardsSql, array $params = []): array {
    return DB::get()->all(
        "WITH cards AS ({$cardsSql})
         SELECT k.classroom_id, k.subject_id, st.student_id, st.student_no, u.full_name,
                ROUND(AVG(sc.best_score), 1) AS avg_score, MAX(sc.last_played) AS last_played
         FROM cards k
         JOIN students st ON st.classroom_id = k.classroom_id
         JOIN users u ON u.user_id = st.user_id AND u.is_active = TRUE
         LEFT JOIN (" . gameScoresSql() . ") sc ON sc.student_id = st.student_id
              AND (k.subject_id IS NULL OR sc.game_id IN (SELECT game_id FROM games WHERE subject_id = k.subject_id))
         GROUP BY k.classroom_id, k.subject_id, st.student_id, st.student_no, u.full_name
         ORDER BY st.student_no NULLS LAST, u.full_name",
        $params);
}

function handleTeacherClassSummary(): never {
    authRole('teacher', 'admin', 'officer');
    ensureTeacherAssignmentSchema();
    $cards = DB::get()->all(
        "SELECT k.classroom_id, k.subject_id, c.grade, c.room_no, sub.name AS subject_name, sub.icon
         FROM (" . teacherCardsSql() . ") k
         JOIN classrooms c ON c.classroom_id = k.classroom_id
         LEFT JOIN subjects sub ON sub.subject_id = k.subject_id
         ORDER BY c.grade, c.room_no, k.subject_id NULLS FIRST");
    $byCard = [];
    foreach (cardStudentRows(teacherCardsSql()) as $r) $byCard["{$r['classroom_id']}:{$r['subject_id']}"][] = $r;
    foreach ($cards as &$card) {
        $rows = $byCard["{$card['classroom_id']}:{$card['subject_id']}"] ?? [];
        $scored = array_filter(array_column($rows, 'avg_score'), fn($v) => $v !== null);
        $card['student_count'] = count($rows);
        $card['avg_score'] = $scored ? round(array_sum($scored) / count($scored), 1) : null;
        $card['needs_attention'] = count(array_filter($rows, fn($r) => needsAttention($r['avg_score'], $r['last_played'])));
        $card['last_played'] = $rows ? max(array_column($rows, 'last_played')) : null;
    }
    DB::ok(['cards' => $cards]);
}

// ผลคะแนนรายเกมของห้อง: เกมที่มอบหมายให้ห้อง (กรองวิชาได้) + ทุกครั้งที่นักเรียนในห้องเล่นเกมเหล่านั้น
function handleTeacherGameResults(): never {
    authRole('teacher', 'admin', 'officer');
    pruneOldScores();
    ensureTeacherAssignmentSchema();
    $db = DB::get();
    $classroomId = (int)($_GET['classroom_id'] ?? 0);
    $subjectId = (int)($_GET['subject_id'] ?? 0) ?: null;
    if (myRole() === 'teacher' && !$db->one(
        "SELECT 1 FROM teacher_assignments WHERE teacher_user_id=? AND classroom_id=?
         AND (subject_id IS NULL OR subject_id = ?::int)",
        [myId(), $classroomId, $subjectId], 'iii'))
        DB::fail('ไม่มีสิทธิ์ดูคะแนนห้องนี้', 403);

    $students = cardStudentRows("SELECT ?::int AS classroom_id, ?::int AS subject_id", [$classroomId, $subjectId]);
    foreach ($students as &$s) $s['needs_attention'] = needsAttention($s['avg_score'], $s['last_played']);

    $games = $db->all(
        "SELECT g.game_id, g.name, g.game_type, sub.name AS subject_name,
                (SELECT array_to_json(array_agg(DISTINCT q.difficulty)) FROM questions q WHERE q.game_id = g.game_id) AS levels
         FROM games g
         JOIN game_classrooms gc ON gc.game_id = g.game_id AND gc.classroom_id = ?
         JOIN subjects sub ON sub.subject_id = g.subject_id
         WHERE (?::int IS NULL OR g.subject_id = ?::int) AND g.is_active = TRUE AND g.status = 'published'
         ORDER BY sub.order_no, g.game_id",
        [$classroomId, $subjectId, $subjectId], 'iii');
    $attempts = $db->all(
        "SELECT sc.student_id, sc.game_id, sc.level, sc.score, sc.time_spent, sc.played_at
         FROM scores sc
         JOIN students st ON st.student_id = sc.student_id AND st.classroom_id = ?
         JOIN game_classrooms gc ON gc.game_id = sc.game_id AND gc.classroom_id = st.classroom_id
         JOIN games g ON g.game_id = sc.game_id
         WHERE (?::int IS NULL OR g.subject_id = ?::int)
         ORDER BY sc.played_at",
        [$classroomId, $subjectId, $subjectId], 'iii');
    DB::ok(['games' => $games, 'attempts' => $attempts, 'students' => $students,
            'attention_rule' => ['min_score' => ATTENTION_MIN_SCORE, 'inactive_days' => ATTENTION_INACTIVE_DAYS]]);
}

// ============================================================
// TEACHER GAMES — ครูสร้างเกมจากแบบเกมที่กำหนดไว้
// ============================================================

const GAME_TYPES = ['mcq', 'truefalse', 'matching', 'linematch', 'sequence', 'categorize'];
const GAME_MAX_QUESTIONS = 50;
const GAME_MAX_IMAGES = 4;
// ด่านเรียงตามลำดับที่ต้องผ่าน ตรงกับ GAME_LEVELS ใน game_types.js
const GAME_LEVELS = ['easy' => 'ง่าย', 'medium' => 'ปานกลาง', 'hard' => 'ยาก'];
const GAME_PASS_SCORE = 80;

// กันเดารหัสผ่าน: ผิดติดกัน LOGIN_MAX_FAILS ครั้งภายใน LOGIN_FAIL_WINDOW_MINUTES นาที ล็อกชื่อนั้น LOGIN_LOCK_MINUTES นาที
// นับตามชื่อที่พิมพ์ ไม่นับตาม IP เพราะนักเรียนทั้งโรงเรียนมักออกเน็ตผ่าน IP เดียวกัน
const LOGIN_MAX_FAILS = 5;
const LOGIN_LOCK_MINUTES = 3;
const LOGIN_FAIL_WINDOW_MINUTES = 15;
// ต้องประกาศก่อน router ข้างล่าง const ระดับไฟล์ของ PHP มีค่าก็ต่อเมื่อรันมาถึงบรรทัดนั้นแล้ว
const OTP_TTL_MINUTES = 10;
const OTP_MAX_ATTEMPTS = 5;

// เพิ่ม scores.level ให้ฐานข้อมูลที่ยังไม่ได้รัน kidlearn_patch_game_levels.sql
function ensureGameLevelSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (tableColumnExists('scores', 'level')) return;
    DB::get()->rawQuery(file_get_contents(__DIR__ . '/kidlearn_patch_game_levels.sql'));
}

// คะแนนเกมของนักเรียน 1 แถวต่อ (student_id, game_id): best_score, play_count, last_played
// best_score = เฉลี่ยคะแนนสูงสุดของทุกด่านที่เกมมี ด่านที่ยังไม่เล่นนับ 0 การได้เต็มแค่ด่านง่ายจึงไม่นับว่าเก่งทั้งเกม
// $where กรองแถวของ scores (alias sc) ก่อนรวม เช่น 'sc.student_id=?'
function gameScoresSql(string $where = 'TRUE'): string {
    ensureGameLevelSchema();
    return "SELECT b.student_id, b.game_id, ROUND(SUM(b.best)::numeric / MAX(gl.n))::int AS best_score,
                   SUM(b.plays)::int AS play_count, MAX(b.last_played) AS last_played
            FROM (SELECT sc.student_id, sc.game_id, sc.level, MAX(sc.score) AS best, COUNT(*) AS plays, MAX(sc.played_at) AS last_played
                  FROM scores sc WHERE {$where} GROUP BY sc.student_id, sc.game_id, sc.level) b
            JOIN (SELECT game_id, difficulty, COUNT(*) OVER (PARTITION BY game_id) AS n
                  FROM (SELECT DISTINCT game_id, difficulty FROM questions) d) gl
              ON gl.game_id = b.game_id AND gl.difficulty = b.level
            GROUP BY b.student_id, b.game_id";
}

// ด่านแรกเปิดเสมอ ด่านถัดไปเปิดเมื่อคะแนนสูงสุดของด่านก่อนหน้าถึง GAME_PASS_SCORE
function studentLevelUnlocked(int $gameId, string $level, int $userId): bool {
    $levels = array_keys(GAME_LEVELS);
    $i = array_search($level, $levels, true);
    if ($i === 0) return true;
    return (bool)DB::get()->one(
        "SELECT 1 FROM scores sc JOIN students st ON st.student_id = sc.student_id
         WHERE sc.game_id = ? AND sc.level = ? AND st.user_id = ? AND sc.score >= ? LIMIT 1",
        [$gameId, $levels[$i - 1], $userId, GAME_PASS_SCORE]);
}

// เปิดให้ games.game_type รับ categorize ในฐานข้อมูลที่ยังไม่ได้รัน kidlearn_patch_categorize_game.sql
function ensureCategorizeSchema(): void {
    if (DB::get()->one("SELECT 1 FROM pg_constraint WHERE conname = 'games_game_type_check'
                        AND pg_get_constraintdef(oid) LIKE '%categorize%'")) return;
    DB::get()->rawQuery(file_get_contents(__DIR__ . '/kidlearn_patch_categorize_game.sql'));
}

function requestGameLevel(mixed $level): string {
    $level = (string)($level ?? 'easy');
    if (!isset(GAME_LEVELS[$level])) DB::fail('ด่านไม่ถูกต้อง', 400);
    return $level;
}

function gameText(mixed $value, int $max, string $label): string {
    $text = trim((string)($value ?? ''));
    if ($text === '') DB::fail("{$label}: ยังไม่ได้กรอก", 400);
    if (mb_strlen($text) > $max) DB::fail("{$label}: ยาวเกิน {$max} ตัวอักษร", 400);
    return $text;
}

function gameTextList(mixed $values, int $min, int $max, int $maxLen, string $label): array {
    if (!is_array($values) || count($values) < $min || count($values) > $max)
        DB::fail("{$label}: ต้องมี " . ($min === $max ? $min : "{$min}-{$max}") . " รายการ", 400);
    $texts = [];
    foreach (array_values($values) as $i => $v) $texts[] = gameText($v, $maxLen, "{$label} รายการที่ " . ($i + 1));
    if (count(array_unique($texts)) !== count($texts)) DB::fail("{$label}: มีรายการซ้ำกัน", 400);
    return $texts;
}

// คำถามจากหน้าสร้างเกม → แถวของ questions/answers ตามแบบเกม
function parseGameQuestion(string $type, mixed $q, int $no): array {
    $label = "ข้อ {$no}";
    if (!is_array($q)) DB::fail("{$label}: รูปแบบข้อมูลไม่ถูกต้อง", 400);
    $defaultText = ['matching' => 'จับคู่ให้ถูกต้อง', 'linematch' => 'โยงเส้นจับคู่ให้ถูกต้อง',
                    'sequence' => 'เรียงลำดับให้ถูกต้อง', 'categorize' => 'แยกบัตรคำลงกลุ่มให้ถูกต้อง'][$type] ?? '';
    $text = gameText(trim((string)($q['text'] ?? '')) ?: $defaultText, 1000, "{$label} โจทย์");
    $answers = [];
    switch ($type) {
        case 'mcq':
            $choices = gameTextList($q['choices'] ?? null, 4, 4, 500, "{$label} ตัวเลือก");
            $correct = $q['correct'] ?? null;
            if (!is_int($correct) || $correct < 0 || $correct > 3) DB::fail("{$label}: ยังไม่ได้เลือกคำตอบที่ถูก", 400);
            foreach ($choices as $i => $c) $answers[] = ['answer_text' => $c, 'is_correct' => $i === $correct];
            break;
        case 'truefalse':
            if (!is_bool($q['answer'] ?? null)) DB::fail("{$label}: ยังไม่ได้เลือกว่าถูกหรือผิด", 400);
            $answers = [['answer_text' => 'ถูก', 'is_correct' => $q['answer']],
                        ['answer_text' => 'ผิด', 'is_correct' => !$q['answer']]];
            break;
        case 'matching':
        case 'linematch':
            $pairs = $q['pairs'] ?? null;
            if (!is_array($pairs)) DB::fail("{$label}: ต้องมี 3-6 คู่", 400);
            $side = fn($key) => array_map(fn($p) => is_array($p) ? ($p[$key] ?? '') : '', $pairs);
            $lefts = gameTextList($side('left'), 3, 6, 300, "{$label} ฝั่งซ้าย");
            $rights = gameTextList($side('right'), 3, 6, 300, "{$label} ฝั่งขวา");
            foreach ($lefts as $i => $left)
                $answers[] = ['answer_text' => $rights[$i], 'is_correct' => true, 'pair_left' => $left, 'pair_right' => $rights[$i]];
            break;
        case 'sequence':
            foreach (gameTextList($q['items'] ?? null, 3, 6, 500, "{$label} ลำดับ") as $i => $item)
                $answers[] = ['answer_text' => $item, 'is_correct' => true, 'seq_order' => $i + 1];
            break;
        case 'categorize':
            // บัตรแต่ละใบเก็บชื่อกลุ่มใน pair_left และลำดับกลุ่มใน pair_right เพื่อให้โหลดกลับได้ลำดับกลุ่มเดิม
            $groups = gameTextList($q['groups'] ?? null, 2, 3, 100, "{$label} กลุ่ม");
            $items = $q['items'] ?? null;
            if (!is_array($items)) DB::fail("{$label}: ต้องมีบัตรคำ 3-6 ใบ", 400);
            $items = array_values($items);
            $texts = gameTextList(array_map(fn($it) => is_array($it) ? ($it['text'] ?? '') : '', $items), 3, 6, 300, "{$label} บัตรคำ");
            $used = [];
            foreach ($items as $i => $it) {
                $g = $it['group'] ?? null;
                if (!is_int($g) || !isset($groups[$g])) DB::fail("{$label} บัตรคำ {$texts[$i]}: ยังไม่ได้เลือกกลุ่ม", 400);
                $used[$g] = true;
                $answers[] = ['answer_text' => $texts[$i], 'is_correct' => true, 'pair_left' => $groups[$g],
                              'pair_right' => (string)$g, 'seq_order' => $i + 1];
            }
            if (count($used) !== count($groups)) DB::fail("{$label}: ทุกกลุ่มต้องมีบัตรคำอย่างน้อย 1 ใบ", 400);
            break;
    }
    $difficulty = (string)($q['difficulty'] ?? '');
    if (!isset(GAME_LEVELS[$difficulty])) DB::fail("{$label}: ยังไม่ได้เลือกด่าน", 400);
    return ['text' => $text, 'explanation' => mb_substr(trim((string)($q['explanation'] ?? '')), 0, 1000) ?: null,
            'images' => gameImageList($q['images'] ?? [], $label), 'difficulty' => $difficulty, 'answers' => $answers];
}

function gameImageList(mixed $images, string $label): array {
    if (!is_array($images)) DB::fail("{$label}: รูปภาพไม่ถูกต้อง", 400);
    $images = array_values(array_unique(array_filter(array_map(fn($u) => trim((string)$u), $images))));
    if (count($images) > GAME_MAX_IMAGES) DB::fail("{$label}: ใส่รูปได้ไม่เกิน " . GAME_MAX_IMAGES . ' รูป', 400);
    return $images;
}

// แถวของ questions/answers → คำถามรูปแบบเดียวกับที่หน้าสร้างเกมส่งมา
function gameQuestionOut(string $type, array $q, array $answers): array {
    $out = ['text' => $q['question_text'], 'explanation' => $q['explanation'] ?? '', 'images' => json_decode($q['images'], true),
            'difficulty' => $q['difficulty']];
    switch ($type) {
        case 'mcq':
            $out['choices'] = array_column($answers, 'answer_text');
            $out['correct'] = (int)array_search(true, array_column($answers, 'is_correct'), true);
            break;
        case 'truefalse':
            $correct = array_values(array_filter($answers, fn($a) => $a['is_correct']))[0] ?? null;
            $out['answer'] = ($correct['answer_text'] ?? '') === 'ถูก';
            break;
        case 'matching':
        case 'linematch':
            $out['pairs'] = array_map(fn($a) => ['left' => $a['pair_left'], 'right' => $a['pair_right']], $answers);
            break;
        case 'sequence':
            $out['items'] = array_column($answers, 'answer_text');
            break;
        case 'categorize':
            $groups = array_column($answers, 'pair_left', 'pair_right');
            ksort($groups);
            $out['groups'] = array_values($groups);
            $out['items'] = array_map(fn($a) => ['text' => $a['answer_text'], 'group' => (int)$a['pair_right']], $answers);
            break;
    }
    return $out;
}

// $level ว่าง = ทุกด่าน (หน้าแก้ไขเกมของครู)
function loadGameQuestions(int $gameId, string $type, ?string $level = null): array {
    $db = DB::get();
    $questions = $db->all("SELECT question_id, question_text, explanation, difficulty, to_json(question_images) AS images FROM questions
                           WHERE game_id=? AND (?::text IS NULL OR difficulty = ?) ORDER BY order_no, question_id",
                          [$gameId, $level, $level]);
    $byQuestion = [];
    foreach ($db->all(
        "SELECT a.question_id, a.answer_text, a.is_correct, a.pair_left, a.pair_right
         FROM answers a JOIN questions q ON q.question_id = a.question_id
         WHERE q.game_id=? AND (?::text IS NULL OR q.difficulty = ?)
         ORDER BY a.question_id, a.seq_order NULLS LAST, a.answer_id", [$gameId, $level, $level]) as $a)
        $byQuestion[$a['question_id']][] = $a;
    return array_map(fn($q) => gameQuestionOut($type, $q, $byQuestion[$q['question_id']] ?? []), $questions);
}

function gameClassroomIds(int $gameId): array {
    return array_map('intval', array_column(DB::get()->all(
        "SELECT classroom_id FROM game_classrooms WHERE game_id=? ORDER BY classroom_id", [$gameId], 'i'), 'classroom_id'));
}

// เกมที่ครูสร้าง (มี created_by) และยังไม่ถูกลบ ครูจัดการได้เฉพาะเกมตัวเอง แอดมินและเจ้าหน้าที่จัดการได้ทุกเกม
function findManagedGame(int $gameId): array {
    $game = DB::get()->one("SELECT * FROM games WHERE game_id=? AND created_by IS NOT NULL AND is_active=TRUE",
        [$gameId], 'i');
    if (!$game || (myRole() === 'teacher' && (int)$game['created_by'] !== myId())) DB::fail('ไม่พบเกม', 404);
    return $game;
}

// ห้องต้องอยู่ชั้นเดียวกับเกม และครูต้องสอนวิชานั้นในชั้น/ห้องนั้นจริง
function checkGameScope(string $grade, int $subjectId, string $rooms): void {
    $db = DB::get();
    $roomCount = count(array_filter(explode(',', trim($rooms, '{}'))));
    $sameGrade = (int)$db->one("SELECT COUNT(*) AS c FROM classrooms WHERE classroom_id = ANY(?::int[]) AND grade=?",
        [$rooms, $grade], 'ss')['c'];
    if ($sameGrade !== $roomCount) DB::fail("ห้องที่เลือกต้องเป็นห้องของชั้น {$grade}", 400);
    if (myRole() !== 'teacher') return;

    $taught = "SELECT c.classroom_id FROM teacher_assignments ta JOIN classrooms c ON c.classroom_id = ta.classroom_id
               WHERE ta.teacher_user_id=? AND c.grade=? AND (ta.subject_id IS NULL OR ta.subject_id=?)";
    if (!$db->one("{$taught} LIMIT 1", [myId(), $grade, $subjectId], 'isi'))
        DB::fail("คุณไม่ได้สอนวิชานี้ในชั้น {$grade}", 400);
    $allowed = (int)$db->one("SELECT COUNT(DISTINCT classroom_id) AS c FROM ({$taught}) t WHERE classroom_id = ANY(?::int[])",
        [myId(), $grade, $subjectId, $rooms], 'isis')['c'];
    if ($allowed !== $roomCount) DB::fail('มีห้องที่คุณไม่ได้สอนวิชานี้', 400);
}

// รูปของเกมเก็บเป็น URL สาธารณะใน questions.question_images คืน path ใน bucket ของรูปที่เกมนี้ใช้อยู่
function gameImagePaths(int $gameId): array {
    $prefix = storagePublicPrefix();
    $urls = array_column(DB::get()->all("SELECT unnest(question_images) AS url FROM questions WHERE game_id=?",
        [$gameId], 'i'), 'url');
    return array_values(array_unique(array_map(fn($u) => substr($u, strlen($prefix)),
        array_filter($urls, fn($u) => str_starts_with($u, $prefix)))));
}

// รูปใหม่ต้องเป็นรูปเกมที่ผู้ใช้คนนี้อัปโหลดเอง กันไม่ให้อ้างรูปของคนอื่นแล้วรูปนั้นถูกลบตอนลบเกม
function checkGameImages(array $questions, array $currentPaths): void {
    $prefix = storagePublicPrefix();
    $paths = [];
    foreach ($questions as $i => $q) foreach ($q['images'] as $url) {
        $path = str_starts_with($url, $prefix) ? substr($url, strlen($prefix)) : '';
        if (!preg_match('#^game/\d+/[0-9a-f]{32}\.\w+$#', $path)) DB::fail('ข้อ ' . ($i + 1) . ': รูปภาพไม่ถูกต้อง', 400);
        if (!in_array($path, $currentPaths, true)) $paths[$path] = $path;
    }
    if (!$paths) return;
    $owned = (int)DB::get()->one("SELECT COUNT(*) AS c FROM image_assets WHERE storage_path = ANY(?::text[]) AND uploaded_by=?",
        [textArrayLiteral($paths), myId()], 'si')['c'];
    if ($owned !== count($paths)) DB::fail('มีรูปภาพที่ไม่ได้อัปโหลดจากบัญชีนี้', 400);
}

function handleTeacherGames(): never {
    authRole('teacher', 'admin', 'officer');
    ensureTeacherAssignmentSchema();
    $own = myRole() === 'teacher' ? ' AND g.created_by = ' . myId() : '';
    $games = DB::get()->all(
        "SELECT g.game_id, g.name, g.description, g.icon, g.game_type, g.grade, g.status, g.time_limit,
                g.subject_id, sub.name AS subject_name, u.full_name AS creator_name,
                (SELECT COUNT(*) FROM questions q WHERE q.game_id = g.game_id) AS question_count,
                COALESCE((SELECT json_agg(gc.classroom_id ORDER BY gc.classroom_id)
                          FROM game_classrooms gc WHERE gc.game_id = g.game_id), '[]') AS classroom_ids
         FROM games g
         JOIN subjects sub ON sub.subject_id = g.subject_id
         LEFT JOIN users u ON u.user_id = g.created_by
         WHERE g.created_by IS NOT NULL AND g.is_active = TRUE{$own}
         ORDER BY g.game_id DESC");
    foreach ($games as &$g) $g['classroom_ids'] = json_decode($g['classroom_ids'], true);
    DB::ok(['games' => $games]);
}

function handleTeacherGame(): never {
    authRole('teacher', 'admin', 'officer');
    ensureGameLevelSchema();
    $game = findManagedGame((int)($_GET['game_id'] ?? 0));
    $gameId = (int)$game['game_id'];
    $game['classroom_ids'] = gameClassroomIds($gameId);
    $game['questions'] = loadGameQuestions($gameId, $game['game_type']);
    DB::ok(['game' => $game]);
}

function handleSaveTeacherGame(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    ensureTeacherAssignmentSchema();
    ensureGameLevelSchema();
    $db = DB::get();
    $gameId = (int)($body['game_id'] ?? 0);
    $isUpdate = $gameId > 0;
    if ($isUpdate) findManagedGame($gameId);

    $name = gameText($body['name'] ?? '', 100, 'ชื่อเกม');
    $type = (string)($body['game_type'] ?? '');
    if (!in_array($type, GAME_TYPES, true)) DB::fail('กรุณาเลือกแบบเกม', 400);
    if ($type === 'categorize') ensureCategorizeSchema();
    $grade = (string)($body['grade'] ?? '');
    if (!in_array($grade, CLASSROOM_GRADES, true)) DB::fail('กรุณาเลือกระดับชั้น', 400);
    $subjectId = (int)($body['subject_id'] ?? 0);
    if (!$db->one("SELECT 1 FROM subjects WHERE subject_id=?", [$subjectId], 'i')) DB::fail('กรุณาเลือกวิชา', 400);
    $status = (string)($body['status'] ?? 'draft');
    if (!in_array($status, ['draft', 'published'], true)) DB::fail('สถานะเกมไม่ถูกต้อง', 400);
    $timeLimit = (int)($body['time_limit'] ?? 60);
    if ($timeLimit < 30 || $timeLimit > 1800) DB::fail('เวลาต้องอยู่ระหว่าง 30-1800 วินาที', 400);
    $icon = mb_substr(trim((string)($body['icon'] ?? '')), 0, 10) ?: '';
    $description = trim((string)($body['description'] ?? '')) ?: null;
    if ($description !== null && mb_strlen($description) > 500) DB::fail('คำอธิบายเกม: ยาวเกิน 500 ตัวอักษร', 400);

    $rawQuestions = $body['questions'] ?? null;
    if (!is_array($rawQuestions) || !$rawQuestions || count($rawQuestions) > GAME_MAX_QUESTIONS)
        DB::fail('ต้องมีคำถาม 1-' . GAME_MAX_QUESTIONS . ' ข้อ', 400);
    $questions = [];
    foreach (array_values($rawQuestions) as $i => $q) $questions[] = parseGameQuestion($type, $q, $i + 1);
    foreach (GAME_LEVELS as $level => $levelName)
        if (!in_array($level, array_column($questions, 'difficulty'), true)) DB::fail("ด่าน{$levelName}ต้องมีคำถามอย่างน้อย 1 ข้อ", 400);

    $rooms = intArrayLiteral($body['classroom_ids'] ?? []);
    if ($status === 'published' && $rooms === '{}') DB::fail('เลือกห้องที่จะให้เล่นเกมนี้อย่างน้อย 1 ห้อง', 400);
    checkGameScope($grade, $subjectId, $rooms);
    $oldImages = $isUpdate ? gameImagePaths($gameId) : [];
    checkGameImages($questions, $oldImages);

    $gameId = $db->transaction(function (DB $db) use ($gameId, $name, $description, $type, $grade, $subjectId, $status, $timeLimit, $icon, $questions, $rooms) {
        if ($gameId) {
            $db->run("UPDATE games SET name=?, description=?, game_type=?, grade=?, subject_id=?, status=?, time_limit=?, icon=?
                      WHERE game_id=?", [$name, $description, $type, $grade, $subjectId, $status, $timeLimit, $icon, $gameId]);
            $db->run("DELETE FROM questions WHERE game_id=?", [$gameId]);
            $db->run("DELETE FROM game_classrooms WHERE game_id=?", [$gameId]);
        } else {
            $gameId = (int)$db->one(
                "INSERT INTO games (name, description, game_type, grade, subject_id, status, time_limit, icon, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?) RETURNING game_id",
                [$name, $description, $type, $grade, $subjectId, $status, $timeLimit, $icon, myId()])['game_id'];
        }

        $questionRows = array_map(fn($q, $i) => ['text' => $q['text'], 'explanation' => $q['explanation'],
            'images' => $q['images'], 'difficulty' => $q['difficulty'], 'ord' => $i + 1], $questions, array_keys($questions));
        $idByOrder = array_column($db->all(
            "INSERT INTO questions (game_id, question_text, explanation, question_images, difficulty, order_no, created_by, updated_by)
             SELECT ?, q.text, q.explanation, ARRAY(SELECT jsonb_array_elements_text(q.images)), q.difficulty, q.ord, ?, ?
             FROM jsonb_to_recordset(?::jsonb) AS q(text TEXT, explanation TEXT, images JSONB, difficulty TEXT, ord INT)
             RETURNING question_id, order_no",
            [$gameId, myId(), myId(), jsonEncodeSafe($questionRows)]), 'question_id', 'order_no');

        $answerRows = [];
        foreach ($questions as $i => $q)
            foreach ($q['answers'] as $a) $answerRows[] = $a + ['question_id' => $idByOrder[$i + 1]];
        $db->run(
            "INSERT INTO answers (question_id, answer_text, is_correct, pair_left, pair_right, seq_order)
             SELECT a.question_id, a.answer_text, a.is_correct, a.pair_left, a.pair_right, a.seq_order
             FROM jsonb_to_recordset(?::jsonb)
                  AS a(question_id INT, answer_text TEXT, is_correct BOOLEAN, pair_left TEXT, pair_right TEXT, seq_order INT)",
            [jsonEncodeSafe($answerRows)]);

        $db->run("INSERT INTO game_classrooms (game_id, classroom_id) SELECT ?, unnest(?::int[])", [$gameId, $rooms]);
        return $gameId;
    });
    storageDeleteImages(array_diff($oldImages, gameImagePaths($gameId)));

    logAudit($isUpdate ? 'update' : 'create', 'game', (string)$gameId, "บันทึกเกม {$name}",
        ['game_type' => $type, 'grade' => $grade, 'status' => $status, 'question_count' => count($questions)]);
    DB::ok(['game_id' => $gameId]);
}

// เกมที่มีคะแนนแล้วซ่อนแทนการลบ เพื่อไม่ให้ประวัติคะแนนของนักเรียนหายไปด้วย
function handleDeleteTeacherGame(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    $game = findManagedGame((int)($body['game_id'] ?? 0));
    $gameId = (int)$game['game_id'];
    $db = DB::get();
    $images = gameImagePaths($gameId);
    // FK ทุกตัวที่ชี้มาที่ games เป็น ON DELETE CASCADE: คะแนน คำถาม และห้องที่มอบหมายถูกลบตามไปด้วย
    $db->run("DELETE FROM games WHERE game_id=?", [$gameId]);
    storageDeleteImages($images);
    logAudit('delete', 'game', (string)$gameId, "ลบเกม {$game['name']}");
    DB::ok(['deleted' => true]);
}

// ── บทเรียน: แยกจากเกม ครูจัดการได้เฉพาะของตัวเอง แอดมินและเจ้าหน้าที่จัดการได้ทุกบท นักเรียนเห็นบทที่มอบหมายให้ห้องตัวเอง ──
const LESSON_SELECT_SQL = "SELECT l.lesson_id, l.title, l.body, l.body_format, l.grade, l.subject_id, l.updated_at,
        sub.name AS subject_name, sub.icon AS subject_icon, l.game_id, g.name AS game_name, l.attachments,
        COALESCE((SELECT json_agg(lc.classroom_id ORDER BY lc.classroom_id)
                  FROM lesson_classrooms lc WHERE lc.lesson_id = l.lesson_id), '[]') AS classroom_ids
    FROM lessons l JOIN subjects sub ON sub.subject_id = l.subject_id
    LEFT JOIN games g ON g.game_id = l.game_id";

function lessonRows(array $rows): array {
    foreach ($rows as &$r) {
        $r['classroom_ids'] = json_decode($r['classroom_ids'], true);
        $r['attachments'] = array_map('lessonFile', json_decode($r['attachments'] ?? '[]', true) ?: []);
    }
    return $rows;
}

function findManagedLesson(int $lessonId): array {
    $lesson = DB::get()->one("SELECT * FROM lessons WHERE lesson_id=?", [$lessonId], 'i');
    if (!$lesson || (myRole() === 'teacher' && (int)$lesson['created_by'] !== myId())) DB::fail('ไม่พบบทเรียน', 404);
    return $lesson;
}

// บทเรียนเก่าเป็นข้อความที่มีบรรทัด ![รูป](URL) บทเรียนจากตัวแก้ไขใหม่เป็น HTML ที่ผ่าน sanitizeLessonHtml แล้ว
function ensureLessonSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    addColumnIfMissing('lessons', 'body_format', "VARCHAR(10) NOT NULL DEFAULT 'text'");
    addColumnIfMissing('lessons', 'game_id', 'INT DEFAULT NULL REFERENCES games(game_id) ON DELETE SET NULL');
    addColumnIfMissing('lessons', 'attachments', "JSONB NOT NULL DEFAULT '[]'");
}

// ไฟล์แนบเก็บใน lessons.attachments เป็น [{path, name, size}] ชื่อและขนาดมาจาก image_assets ไม่ใช่จาก client
function lessonFile(array $f): array {
    return $f + ['url' => storagePublicPrefix(LESSON_FILE_BUCKET) . $f['path']];
}

function lessonFilePaths(?string $json): array {
    return array_column(json_decode($json ?? '[]', true) ?: [], 'path');
}

// คืน path ใน bucket ของทุกรูป และปฏิเสธ URL ที่ไม่ใช่รูปบทเรียนของระบบ
const LESSON_IMAGE_TOKEN = '/!\[[^\]\n]*\]\(([^)\s]+)\)/u';

function lessonImagePaths(string $text, string $format): array {
    preg_match_all($format === 'html' ? '/<img src="([^"]*)"/' : LESSON_IMAGE_TOKEN, $text, $m);
    $prefix = storagePublicPrefix();
    $paths = [];
    foreach ($m[1] as $url) {
        $path = str_starts_with($url, $prefix) ? substr($url, strlen($prefix)) : '';
        if (!preg_match('#^lesson/\d+/[0-9a-f]{32}\.\w+$#', $path)) DB::fail('เนื้อหาบทเรียนมีรูปภาพที่ไม่ถูกต้อง', 400);
        $paths[$path] = $path;
    }
    return array_values($paths);
}

// นักเรียนเปิดดู HTML ที่ครูเขียน จึงสร้าง HTML ใหม่จาก tag ที่อนุญาตเท่านั้น attribute อื่นทิ้งหมด
const LESSON_HTML_TAGS = ['p', 'h2', 'h3', 'strong', 'em', 'u', 'ol', 'ul', 'li', 'br', 'img'];
const LESSON_HTML_DROP = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'svg', 'math', 'noscript', 'textarea', 'select', 'head', 'title'];

function sanitizeLessonHtml(string $html): string {
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return lessonHtmlChildren($doc->getElementsByTagName('body')->item(0));
}

function lessonHtmlChildren(DOMNode $node): string {
    $out = '';
    foreach ($node->childNodes as $c) {
        if ($c instanceof DOMText) {
            $out .= htmlspecialchars(str_replace("\u{A0}", ' ', $c->data), ENT_QUOTES);
            continue;
        }
        if (!$c instanceof DOMElement) continue;
        $tag = strtolower($c->tagName);
        if (in_array($tag, LESSON_HTML_DROP, true)) continue;
        if (!in_array($tag, LESSON_HTML_TAGS, true)) { $out .= lessonHtmlChildren($c); continue; }
        if ($tag === 'img') {
            $width = (int)$c->getAttribute('width');
            $out .= '<img src="' . htmlspecialchars($c->getAttribute('src'), ENT_QUOTES) . '"'
                . ($width > 0 ? ' width="' . min($width, 2000) . '"' : '') . '>';
            continue;
        }
        if ($tag === 'br') { $out .= '<br>'; continue; }
        $align = in_array($tag, ['p', 'h2', 'h3', 'li'], true)
            && preg_match('/\bql-align-(center|right|justify)\b/', $c->getAttribute('class'), $m) ? " class=\"ql-align-{$m[1]}\"" : '';
        $out .= "<{$tag}{$align}>" . lessonHtmlChildren($c) . "</{$tag}>";
    }
    return $out;
}

function handleTeacherLessons(): never {
    authRole('teacher', 'admin', 'officer');
    ensureLessonSchema();
    $own = myRole() === 'teacher' ? ' WHERE l.created_by = ' . myId() : '';
    DB::ok(['lessons' => lessonRows(DB::get()->all(LESSON_SELECT_SQL . "{$own} ORDER BY l.lesson_id DESC"))]);
}

function handleSaveLesson(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    ensureTeacherAssignmentSchema();
    ensureLessonSchema();
    $db = DB::get();
    $lessonId = (int)($body['lesson_id'] ?? 0);
    $old = $lessonId ? findManagedLesson($lessonId) : null;
    $oldImages = $old ? lessonImagePaths($old['body'], $old['body_format']) : [];
    $oldFiles = $old ? lessonFilePaths($old['attachments']) : [];

    $title = gameText($body['title'] ?? '', 200, 'ชื่อบทเรียน');
    $text = sanitizeLessonHtml((string)($body['body'] ?? ''));
    if (trim(html_entity_decode(strip_tags($text))) === '' && !str_contains($text, '<img')) DB::fail('เนื้อหาบทเรียน: ยังไม่ได้กรอก', 400);
    if (mb_strlen($text) > 50000) DB::fail('เนื้อหาบทเรียน: ยาวเกิน 50000 ตัวอักษร', 400);
    $images = lessonImagePaths($text, 'html');
    // รูปใหม่ต้องเป็นรูปที่ผู้ใช้คนนี้อัปโหลดเอง กันไม่ให้อ้างรูปของคนอื่นแล้วรูปนั้นถูกลบตอนลบบทเรียน
    $newImages = array_values(array_diff($images, $oldImages));
    if ($newImages && (int)$db->one("SELECT COUNT(*) AS c FROM image_assets WHERE storage_path = ANY(?::text[]) AND uploaded_by=?",
            [textArrayLiteral($newImages), myId()], 'si')['c'] !== count($newImages))
        DB::fail('มีรูปภาพที่ไม่ได้อัปโหลดจากบัญชีนี้', 400);
    $files = array_values(array_unique(array_map('strval', is_array($body['files'] ?? null) ? $body['files'] : [])));
    if (count($files) > LESSON_FILE_MAX_COUNT) DB::fail('แนบไฟล์ได้ไม่เกิน ' . LESSON_FILE_MAX_COUNT . ' ไฟล์', 400);
    foreach ($files as $p) if (!preg_match('#^lesson-file/\d+/[0-9a-f]{32}\.\w+$#', $p)) DB::fail('ไฟล์แนบไม่ถูกต้อง', 400);
    $assets = $files ? array_column($db->all(
        "SELECT storage_path, original_filename, byte_size, uploaded_by FROM image_assets WHERE bucket_id=? AND storage_path = ANY(?::text[])",
        [LESSON_FILE_BUCKET, textArrayLiteral($files)]), null, 'storage_path') : [];
    foreach ($files as $p) {
        $a = $assets[$p] ?? null;
        // ไฟล์ที่เพิ่งแนบต้องเป็นของผู้ใช้คนนี้ กันไม่ให้อ้างไฟล์ของคนอื่นแล้วไฟล์นั้นถูกลบตอนลบบทเรียน
        if (!$a || (!in_array($p, $oldFiles, true) && (int)$a['uploaded_by'] !== myId())) DB::fail('มีไฟล์แนบที่ไม่ได้อัปโหลดจากบัญชีนี้', 400);
    }
    $attachments = jsonEncodeSafe(array_map(fn($p) => ['path' => $p, 'name' => $assets[$p]['original_filename'], 'size' => (int)$assets[$p]['byte_size']], $files));
    $grade = (string)($body['grade'] ?? '');
    if (!in_array($grade, CLASSROOM_GRADES, true)) DB::fail('กรุณาเลือกระดับชั้น', 400);
    $subjectId = (int)($body['subject_id'] ?? 0);
    if (!$db->one("SELECT 1 FROM subjects WHERE subject_id=?", [$subjectId], 'i')) DB::fail('กรุณาเลือกวิชา', 400);
    $rooms = intArrayLiteral($body['classroom_ids'] ?? []);
    checkGameScope($grade, $subjectId, $rooms);
    $gameId = (int)($body['game_id'] ?? 0) ?: null;
    if ($gameId) {
        $game = findManagedGame($gameId);
        if ((int)$game['subject_id'] !== $subjectId || $game['grade'] !== $grade) DB::fail('เกมที่เลือกต้องเป็นวิชาและชั้นเดียวกับบทเรียน', 400);
    }

    $lessonId = $db->transaction(function (DB $db) use ($lessonId, $title, $text, $grade, $subjectId, $rooms, $gameId, $attachments) {
        if ($lessonId) {
            $db->run("UPDATE lessons SET title=?, body=?, body_format='html', grade=?, subject_id=?, game_id=?, attachments=?::jsonb, updated_at=NOW() WHERE lesson_id=?",
                [$title, $text, $grade, $subjectId, $gameId, $attachments, $lessonId]);
            $db->run("DELETE FROM lesson_classrooms WHERE lesson_id=?", [$lessonId]);
        } else {
            $lessonId = (int)$db->one(
                "INSERT INTO lessons (title, body, body_format, grade, subject_id, game_id, attachments, created_by) VALUES (?,?,'html',?,?,?,?::jsonb,?) RETURNING lesson_id",
                [$title, $text, $grade, $subjectId, $gameId, $attachments, myId()])['lesson_id'];
        }
        $db->run("INSERT INTO lesson_classrooms (lesson_id, classroom_id) SELECT ?, unnest(?::int[])", [$lessonId, $rooms]);
        return $lessonId;
    });
    storageDeleteImages(array_values(array_diff($oldImages, $images)));
    storageDeleteImages(array_values(array_diff($oldFiles, $files)), LESSON_FILE_BUCKET);
    logAudit('save', 'lesson', (string)$lessonId, "บันทึกบทเรียน {$title}", ['grade' => $grade, 'subject_id' => $subjectId]);
    DB::ok(['lesson_id' => $lessonId]);
}

function handleDeleteLesson(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    ensureLessonSchema();
    $lesson = findManagedLesson((int)($body['lesson_id'] ?? 0));
    DB::get()->run("DELETE FROM lessons WHERE lesson_id=?", [(int)$lesson['lesson_id']]);
    storageDeleteImages(lessonImagePaths($lesson['body'], $lesson['body_format']));
    storageDeleteImages(lessonFilePaths($lesson['attachments']), LESSON_FILE_BUCKET);
    logAudit('delete', 'lesson', (string)$lesson['lesson_id'], "ลบบทเรียน {$lesson['title']}");
    DB::ok(['deleted' => true]);
}

// ผู้ปกครองได้แค่ชื่อบทเรียนที่ผูกกับเกม เพื่อแนะนำว่าลูกควรอ่านบทไหน ไม่ได้เนื้อหา
function handleStudentLessons(): never {
    authRole('student', 'parent');
    ensureLessonSchema();
    $lessons = lessonRows(DB::get()->all(LESSON_SELECT_SQL . "
        WHERE EXISTS (SELECT 1 FROM lesson_classrooms lc JOIN students st ON st.classroom_id = lc.classroom_id
                      WHERE lc.lesson_id = l.lesson_id AND st.user_id = ?)
        ORDER BY sub.order_no, l.lesson_id DESC", [viewedStudentUserId()]));
    if (myRole() === 'parent') foreach ($lessons as &$l) unset($l['body'], $l['body_format'], $l['attachments']);
    DB::ok(['lessons' => $lessons]);
}

// ใช้กับ alias g และต้องส่ง user_id ของนักเรียนเป็นพารามิเตอร์
const STUDENT_PLAYABLE_GAME_SQL = "g.status = 'published' AND g.is_active = TRUE AND EXISTS (
    SELECT 1 FROM game_classrooms gc JOIN students st ON st.classroom_id = gc.classroom_id
    WHERE gc.game_id = g.game_id AND st.user_id = ?)";

// ผู้ปกครองดูได้เฉพาะบุตรหลานที่ผูกบัญชีไว้แล้ว ต้องระบุ student_id เสมอ
function assertParentOf(int $studentId): void {
    $ok = $studentId && DB::get()->one(
        "SELECT 1 FROM parents p JOIN parent_student ps ON ps.parent_id = p.parent_id
         WHERE p.user_id = ? AND ps.student_id = ?", [myId(), $studentId], 'ii');
    if (!$ok) DB::fail('ไม่มีสิทธิ์ดูข้อมูลนักเรียนคนนี้', 403);
}

// นักเรียนดูข้อมูลของตัวเอง ผู้ปกครองส่ง student_id ของบุตรหลานมา
function viewedStudentUserId(): int {
    if (myRole() !== 'parent') return myId();
    $studentId = (int)($_GET['student_id'] ?? 0);
    assertParentOf($studentId);
    return (int)DB::get()->one("SELECT user_id FROM students WHERE student_id=?", [$studentId], 'i')['user_id'];
}

const SCORE_KEEP_DAYS = 7;

// ลบคะแนนที่เก่ากว่า SCORE_KEEP_DAYS วัน ยกเว้นคะแนนดีที่สุดของนักเรียนแต่ละคนในแต่ละด่านของแต่ละเกม (ดาวและการปลดด่านคิดจากคะแนนนี้)
// เรียกจากหลายที่แต่ทำงานจริงไม่เกินชั่วโมงละครั้ง และรันซ้ำได้ผลเท่าเดิม
function pruneOldScores(): void {
    ensureGameLevelSchema();
    $stamp = sys_get_temp_dir() . '/kidlearn_prune_scores.stamp';
    if (is_file($stamp) && filemtime($stamp) > time() - 3600) return;
    touch($stamp);
    // เกมที่เคยลบแบบซ่อนไว้ (is_active=FALSE) ก่อนเปลี่ยนมาลบจริง: ลบทิ้งพร้อมคะแนน
    DB::get()->run("DELETE FROM games WHERE is_active = FALSE");
    DB::get()->run(
        "DELETE FROM scores s USING (
             SELECT score_id, ROW_NUMBER() OVER (PARTITION BY student_id, game_id, level ORDER BY score DESC, played_at DESC) AS rn
             FROM scores
         ) r
         WHERE s.score_id = r.score_id AND r.rn > 1 AND s.played_at < NOW() - INTERVAL '" . SCORE_KEEP_DAYS . " days'");
}

// levels: ด่านที่มีคำถาม เรียงตาม GAME_LEVELS พร้อมคะแนนสูงสุดและสถานะปลดล็อก
function handleStudentGames(): never {
    authRole('student', 'parent');
    pruneOldScores();
    $userId = viewedStudentUserId();
    $games = DB::get()->all(
        "SELECT g.game_id, g.name, g.description, g.icon, g.game_type, g.time_limit, g.subject_id,
                sub.name AS subject_name, sub.icon AS subject_icon, sub.color AS subject_color,
                (SELECT COUNT(*) FROM questions q WHERE q.game_id = g.game_id) AS question_count,
                mine.best_score, COALESCE(mine.play_count, 0) AS play_count,
                (SELECT COALESCE(json_object_agg(lv.difficulty, json_build_object('question_count', lv.n, 'best_score', lv.best)), '{}')
                 FROM (SELECT q.difficulty, COUNT(*) AS n,
                              (SELECT MAX(sc.score) FROM scores sc JOIN students st ON st.student_id = sc.student_id
                               WHERE sc.game_id = g.game_id AND sc.level = q.difficulty AND st.user_id = ?) AS best
                       FROM questions q WHERE q.game_id = g.game_id GROUP BY q.difficulty) lv) AS levels
         FROM games g JOIN subjects sub ON sub.subject_id = g.subject_id
         LEFT JOIN LATERAL (" . gameScoresSql(
             'sc.game_id = g.game_id AND sc.student_id = (SELECT student_id FROM students WHERE user_id = ?)') . "
         ) mine ON TRUE
         WHERE " . STUDENT_PLAYABLE_GAME_SQL . "
         ORDER BY sub.order_no, g.game_id DESC",
        [$userId, $userId, $userId]);
    foreach ($games as &$g) {
        $byLevel = json_decode($g['levels'], true);
        $g['levels'] = [];
        $prevBest = GAME_PASS_SCORE;
        foreach (GAME_LEVELS as $level => $_) {
            $best = $byLevel[$level]['best_score'] ?? null;
            if (isset($byLevel[$level])) $g['levels'][] = ['level' => $level, 'question_count' => (int)$byLevel[$level]['question_count'],
                'best_score' => $best, 'unlocked' => $prevBest >= GAME_PASS_SCORE];
            $prevBest = $best ?? 0;
        }
    }
    DB::ok(['games' => $games]);
}

// นักเรียนเล่นได้เฉพาะเกมที่มอบหมายให้ห้องตัวเองและด่านที่ปลดแล้ว ครู/แอดมินเปิดเกมของตัวเองได้ทุกด่านเพื่อดูตัวอย่าง
function handleGamePlay(): never {
    authRole('student', 'teacher', 'admin', 'officer');
    ensureGameLevelSchema();
    $gameId = (int)($_GET['game_id'] ?? 0);
    $level = requestGameLevel($_GET['level'] ?? null);
    if (myRole() === 'student') {
        $game = DB::get()->one("SELECT * FROM games g WHERE g.game_id = ? AND " . STUDENT_PLAYABLE_GAME_SQL,
            [$gameId, myId()]);
        if (!$game) DB::fail('ไม่พบเกม', 404);
        if (!studentLevelUnlocked($gameId, $level, myId()))
            DB::fail('ด่านนี้ยังล็อกอยู่ ต้องได้ ' . GAME_PASS_SCORE . ' คะแนนขึ้นไปในด่านก่อนหน้า', 403);
    } else {
        $game = findManagedGame($gameId);
    }
    $questions = loadGameQuestions((int)$game['game_id'], $game['game_type'], $level);
    if (!$questions) DB::fail('ด่านนี้ยังไม่มีคำถาม', 404);
    $levels = array_keys(GAME_LEVELS);
    $next = $levels[array_search($level, $levels, true) + 1] ?? null;
    if ($next && !DB::get()->one("SELECT 1 FROM questions WHERE game_id = ? AND difficulty = ? LIMIT 1", [$gameId, $next])) $next = null;
    DB::ok(['game' => [
        'game_id' => (int)$game['game_id'], 'name' => $game['name'], 'icon' => $game['icon'],
        'game_type' => $game['game_type'], 'time_limit' => (int)$game['time_limit'], 'subject_id' => (int)$game['subject_id'],
        'level' => $level, 'next_level' => $next, 'pass_score' => GAME_PASS_SCORE, 'questions' => $questions,
    ]]);
}

// shortcut: คะแนนคิดในเบราว์เซอร์แล้วส่งมา นักเรียนปลอมคะแนนได้ ถ้าคะแนนมีผลจริงจังให้ย้ายไปตรวจคำตอบฝั่งเซิร์ฟเวอร์
function handleSaveScore(): never {
    global $body;
    authRole('student');
    ensureGameLevelSchema();
    $db = DB::get();
    $gameId = (int)($body['game_id'] ?? 0);
    $level = requestGameLevel($body['level'] ?? null);
    $score = $body['score'] ?? null;
    if (!is_int($score) || $score < 0 || $score > 100) DB::fail('คะแนนต้องอยู่ระหว่าง 0-100', 400);
    $timeSpent = max(0, min(86400, (int)($body['time_spent'] ?? 0)));

    $st = $db->one("SELECT student_id FROM students WHERE user_id=?", [myId()], 'i');
    if (!$st) DB::fail('ไม่พบข้อมูลนักเรียน', 403);
    if (!$db->one("SELECT 1 FROM games g WHERE g.game_id = ? AND " . STUDENT_PLAYABLE_GAME_SQL, [$gameId, myId()]))
        DB::fail('ไม่พบเกม', 404);
    if (!studentLevelUnlocked($gameId, $level, myId())) DB::fail('ด่านนี้ยังล็อกอยู่', 403);

    $studentId = (int)$st['student_id'];
    $scoreId = (int)$db->one(
        "INSERT INTO scores (student_id, game_id, level, score, time_spent) VALUES (?,?,?,?,?) RETURNING score_id",
        [$studentId, $gameId, $level, $score, $timeSpent])['score_id'];
    logAudit('score_saved', 'score', (string)$scoreId, 'บันทึกผลการเล่นเกม',
        ['student_id' => $studentId, 'game_id' => $gameId, 'level' => $level, 'score' => $score]);
    pruneOldScores();
    DB::ok(['score_id' => $scoreId, 'score' => $score]);
}

function jsonEncodeSafe(array $data): string {
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function logAudit(string $actionType, string $entityType, string $entityId = '', string $summary = '', array $meta = []): void {
    ensureAdvancedSchema();
    $db = DB::get();
    $db->run(
        "INSERT INTO audit_logs (user_id, actor_role, action_type, entity_type, entity_id, summary, meta_json)
         VALUES (?,?,?,?,?,?,?)",
        [myId() ?: null, myRole() ?: null, $actionType, $entityType, $entityId ?: null, $summary ?: null, jsonEncodeSafe($meta)],
        'sssssss'
    );
}

function createParentNotification(int $studentId, string $title, string $message, string $type = 'info', string $icon = '', string $eventKey = ''): void {
    $db = DB::get();
    $parents = $db->all(
        "SELECT p.parent_id
         FROM parent_student ps
         JOIN parents p ON p.parent_id = ps.parent_id
         WHERE ps.student_id=?",
        [$studentId], 'i'
    );
    foreach ($parents as $parent) {
        $db->run(
            "INSERT INTO parent_notifications (parent_id, student_id, ico, title, message, notif_type, event_key)
             VALUES (?,?,?,?,?,?,?)",
            [$parent['parent_id'], $studentId, $icon, $title, $message, $type, $eventKey ?: null],
            'iisssss'
        );
    }
}

// ── ROUTER ────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';
$body   = parseRequestBody();

enforceRequestPolicy($action, $body);

if ($action !== 'health') {
    ensureAdvancedSchema();
}

match ($action) {
    'login'           => handleLogin(),
    'logout'          => handleLogout(),
    'register'        => handleRegister(),
    'me'              => handleMe(),
    'update_profile'  => handleUpdateProfile(),
    'change_password' => handleChangePassword(),
    'request_password_otp' => handleRequestPasswordOtp(),
    'upload_image'    => handleUploadImage(),
    'upload_lesson_file' => handleUploadLessonFile(),
    'subjects'        => handleSubjects(),
    'scores'          => handleScores(),
    'my_children'     => handleMyChildren(),
    'auto_link'       => handleAutoLink(),
    'unlink_child'    => handleUnlinkChild(),
    'teacher_stats'   => handleTeacherStats(),
    'all_students'    => handleAllStudents(),
    'classrooms'      => handleClassrooms(),
    'add_classroom'   => handleAddClassroom(),
    'delete_classroom' => handleDeleteClassroom(),
    'choose_classroom' => handleChooseClassroom(),
    'teacher_assignments'      => handleTeacherAssignments(),
    'save_teacher_assignments' => handleSaveTeacherAssignments(),
    'add_teacher_room'         => handleTeacherRoom(true),
    'remove_teacher_room'      => handleTeacherRoom(false),
    'teacher_create_students'  => handleTeacherCreateStudents(),
    'set_student_no'           => handleSetStudentNo(),
    'teacher_class_summary'    => handleTeacherClassSummary(),
    'teacher_game_results'     => handleTeacherGameResults(),
    'teacher_games'            => handleTeacherGames(),
    'teacher_game'             => handleTeacherGame(),
    'save_teacher_game'        => handleSaveTeacherGame(),
    'delete_teacher_game'      => handleDeleteTeacherGame(),
    'teacher_lessons'          => handleTeacherLessons(),
    'save_lesson'              => handleSaveLesson(),
    'delete_lesson'            => handleDeleteLesson(),
    'student_lessons'          => handleStudentLessons(),
    'student_games'            => handleStudentGames(),
    'game_play'                => handleGamePlay(),
    'save_score'               => handleSaveScore(),
    'student_plans'     => handleStudentPlansV2(),
    'create_plan'       => handleCreatePlanV3(),
    'health'            => handleHealthCheck(),
    // 2.0 admin users
    'admin_users'        => handleAdminUsers(),
    'admin_toggle_user'  => handleAdminToggleUser(),
    'admin_delete_user'  => handleAdminDeleteUser(),
    'admin_reset_pass'   => handleAdminResetPassword(),
    // 3.0 subjects
    'save_subject'       => handleSaveSubject(),
    'toggle_subject'     => handleToggleSubject(),
    'delete_subject'     => handleDeleteSubject(),
    // 8.0 reports
    'report'             => handleReportV2(),
    // forgot/reset password
    'forgot_password'    => handleForgotPassword(),
    'reset_password'     => handleResetPassword(),
    'validate_email'     => handleValidateEmail(),
    // officer endpoints
    'officer_users'        => handleOfficerUsers(),
    'officer_update_user'  => handleOfficerUpdateUser(),
    'officer_delete_user'  => handleOfficerDeleteUser(),
    'officer_create_staff' => handleOfficerCreateStaff(),
    'teacher_codes'        => handleTeacherCodes(),
    'create_teacher_code'  => handleCreateTeacherCode(),
    'delete_teacher_code'  => handleDeleteTeacherCode(),
    // admin create staff
    'admin_create_staff'   => handleAdminCreateStaff(),
    // executive endpoints
    'executive_dashboard' => handleExecutiveDashboard(),
    'executive_users'     => handleExecutiveUsers(),
    'executive_content'   => handleExecutiveContent(),
    default              => DB::fail("Unknown action: $action", 404),
};

// ============================================================
// AUTH
// ============================================================


function ensureLoginFailureSchema(): void {
    if (tableColumnExists('login_failures', 'login_key')) return;
    DB::get()->rawQuery(file_get_contents(__DIR__ . '/kidlearn_patch_login_failures.sql'));
}

function failLoginIfLocked(string $key): void {
    $row = DB::get()->one("SELECT CEIL(EXTRACT(EPOCH FROM locked_until - NOW()) / 60) AS minutes
                           FROM login_failures WHERE login_key=? AND locked_until > NOW()", [$key]);
    if ($row) DB::fail("ใส่รหัสผ่านผิดหลายครั้ง ลองใหม่อีกครั้งใน {$row['minutes']} นาที", 429);
}

// คืนจำนวนครั้งที่ยังลองได้ก่อนถูกล็อก (0 = เพิ่งถูกล็อก)
function recordLoginFailure(string $key): int {
    $db = DB::get();
    $db->run("DELETE FROM login_failures WHERE updated_at < NOW() - INTERVAL '1 day'");
    $fails = (int)$db->one(
        "INSERT INTO login_failures (login_key, fails) VALUES (?, 1)
         ON CONFLICT (login_key) DO UPDATE SET updated_at = NOW(),
             fails = CASE WHEN login_failures.updated_at < NOW() - INTERVAL '" . LOGIN_FAIL_WINDOW_MINUTES . " minutes'
                          THEN 1 ELSE login_failures.fails + 1 END
         RETURNING fails", [$key])['fails'];
    if ($fails < LOGIN_MAX_FAILS) return LOGIN_MAX_FAILS - $fails;
    $db->run("UPDATE login_failures SET fails = 0, locked_until = NOW() + INTERVAL '" . LOGIN_LOCK_MINUTES . " minutes'
              WHERE login_key=?", [$key]);
    return 0;
}

function handleLogin(): never {
    global $body;
    $db   = DB::get();
    ensureClassroomSchema();
    ensureLoginFailureSchema();
    $u    = trim($body['username'] ?? $_POST['username'] ?? '');
    $pass = $body['password'] ?? $_POST['password'] ?? '';
    if (!$u || !$pass) DB::fail('กรุณากรอกชื่อผู้ใช้และรหัสผ่าน', 400);
    $loginKey = mb_strtolower(mb_substr($u, 0, 255));
    failLoginIfLocked($loginKey);

    $user = $db->one(
        "SELECT u.*, s.student_id, s.grade, s.parent_phone, s.classroom_id, c.room_no, s.student_no,
                p.parent_id, p.phone,
                t.teacher_id, t.department,
                o.officer_id, o.permissions as officer_permissions,
                e.executive_id, e.title as executive_title, e.permissions as executive_permissions
         FROM users u
         LEFT JOIN students s ON s.user_id = u.user_id
         LEFT JOIN classrooms c ON c.classroom_id = s.classroom_id
         LEFT JOIN parents  p ON p.user_id = u.user_id
         LEFT JOIN teachers t ON t.user_id = u.user_id
         LEFT JOIN officers o ON o.user_id = u.user_id
         LEFT JOIN executives e ON e.user_id = u.user_id
         WHERE (u.username=? OR u.email=?) AND u.is_active=TRUE",
        [$u, $u], 'ss'
    );
    if (!$user || !password_verify($pass, $user['password'])) {
        $left = recordLoginFailure($loginKey);
        if (!$left) DB::fail('ใส่รหัสผ่านผิดหลายครั้ง ลองใหม่อีกครั้งใน ' . LOGIN_LOCK_MINUTES . ' นาที', 429);
        if ($left <= 2) DB::fail("ชื่อผู้ใช้หรือรหัสผ่านผิด ลองได้อีก {$left} ครั้ง จากนั้นต้องรอ " . LOGIN_LOCK_MINUTES . ' นาที', 401);
        DB::fail('ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง', 401);
    }
    $db->run("DELETE FROM login_failures WHERE login_key=?", [$loginKey]);

    unset($user['password']);

    // ดึง children list ถ้าเป็น parent
    if ($user['role'] === 'parent' && $user['parent_id']) {
        $kids = $db->all(
            "SELECT student_id FROM parent_student WHERE parent_id=?",
            [$user['parent_id']], 'i'
        );
        $user['children'] = array_column($kids, 'student_id');
    } else {
        $user['children'] = [];
    }

    session_regenerate_id(true);
    $_SESSION['user'] = $user;
    unset($_SESSION['csrf_token']);
    DB::ok(['user' => $user]);
}

function handleLogout(): never {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
    DB::ok();
}

// ── normalize เบอร์โทรให้เป็น 10 หลักเสมอ ──
function normalizePhone(string $raw): string {
    $p = preg_replace('/\D/', '', $raw);
    if (strlen($p) === 9) $p = '0' . $p;  // 812345678 → 0812345678
    return $p;
}

// ── เปลี่ยนเบอร์ผู้ปกครอง แล้วย้ายเบอร์ของนักเรียนที่ผูกกับเบอร์เดิมไปเป็นเบอร์ใหม่ ──
function setParentPhone(int $uid, string $raw): void {
    $db    = DB::get();
    $phone = normalizePhone($raw);
    if (strlen($phone) < 9) DB::fail('เบอร์โทรไม่ถูกต้อง', 400);

    $p = $db->one("SELECT parent_id, phone FROM parents WHERE user_id=?", [$uid], 'i');
    if (!$p) return;
    $old = normalizePhone($p['phone'] ?? '');
    if ($phone === $old) return;
    if ($db->one("SELECT 1 FROM parents WHERE phone=? AND user_id<>?", [$phone, $uid], 'si'))
        DB::fail('เบอร์โทรนี้ถูกใช้แล้ว', 409);

    $db->run("UPDATE parents SET phone=? WHERE user_id=?", [$phone, $uid], 'si');
    if ($old) {
        $db->run("UPDATE students SET parent_phone=? WHERE parent_phone=? OR parent_phone=?",
            [$phone, $old, ltrim($old, '0')], 'sss');
    }

    $students = $db->all("SELECT student_id FROM students WHERE parent_phone=? OR parent_phone=?",
        [$phone, ltrim($phone, '0')], 'ss');
    foreach ($students as $s) {
        $db->run("INSERT INTO parent_student (parent_id,student_id) VALUES (?,?) ON CONFLICT DO NOTHING",
            [$p['parent_id'], $s['student_id']], 'ii');
    }
}

function handleRegister(): never {
    global $body;
    $db    = DB::get();
    $name  = trim($body['full_name']  ?? '');
    $uname = trim($body['username']   ?? '');
    $email = trim($body['email']      ?? '');
    $pass  = $body['password']        ?? '';
    $role  = $body['role']            ?? 'student';

    if (!$name || !$uname || !$email || !$pass) DB::fail('กรุณากรอกข้อมูลให้ครบ', 400);
    if (strlen($pass) < 6)                      DB::fail('รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร', 400);
    // officer/executive สร้างได้เฉพาะผ่าน admin_create_staff / officer_create_staff
    if (!in_array($role, ['student','parent','teacher'], true)) DB::fail('role ไม่ถูกต้อง', 400);
    $teacherCode = trim((string)($body['teacher_code'] ?? ''));
    if ($role === 'teacher') {
        ensureTeacherCodeSchema();
        // ต้องมีรหัสที่ admin/officer สร้างไว้ กันคนทั่วไปสมัครเป็นครู
        if ($teacherCode === '' || !$db->one("SELECT 1 FROM teacher_codes WHERE code=? AND used_at IS NULL", [$teacherCode]))
            DB::fail('รหัสประจำตัวครูไม่ถูกต้องหรือถูกใช้ไปแล้ว', 403);
    }

    if ($db->one("SELECT 1 FROM users WHERE username=?", [$uname], 's'))
        DB::fail('ชื่อผู้ใช้นี้ถูกใช้แล้ว', 409);
    if ($db->one("SELECT 1 FROM users WHERE email=?", [$email], 's'))
        DB::fail('อีเมลนี้ถูกใช้แล้ว', 409);

    $hash = password_hash($pass, PASSWORD_BCRYPT);

    // DB::fail ภายในจะ rollback แถว users ที่เพิ่งเพิ่มไปด้วย
    $uid = $db->transaction(function (DB $db) use ($body, $uname, $email, $hash, $role, $name, $teacherCode) {
        $db->run("INSERT INTO users (username,email,password,role,full_name) VALUES (?,?,?,?,?)",
            [$uname, $email, $hash, $role, $name], 'sssss');
        $uid = $db->insertId();

        if ($role === 'student') {
            $room = findClassroom($body['classroom_id'] ?? 0);
            $pp = normalizePhone($body['parent_phone'] ?? '');
            if (!$pp || strlen($pp) < 9) DB::fail('กรุณากรอกเบอร์โทรผู้ปกครองให้ถูกต้อง', 400);
            $no = parseStudentNo($body['student_no'] ?? null);
            if (!$no) DB::fail('กรุณากรอกเลขที่เป็นตัวเลข 1-99', 400);
            if ($db->one("SELECT 1 FROM students WHERE classroom_id=? AND student_no=?", [$room['classroom_id'], $no], 'ii'))
                DB::fail("เลขที่ $no ในห้องนี้มีคนใช้แล้ว ถ้าเป็นเลขที่ของคุณจริงให้แจ้งครู", 409);
            insertStudent($db, $uid, $room, $pp, $no);
        }

        if ($role === 'parent') {
            $phone = normalizePhone($body['phone'] ?? '');
            if (!$phone || strlen($phone) < 9) DB::fail('กรุณากรอกเบอร์โทรให้ถูกต้อง', 400);
            if ($db->one("SELECT 1 FROM parents WHERE phone=?", [$phone], 's'))
                DB::fail('เบอร์โทรนี้ถูกใช้แล้ว', 409);
            $db->run("INSERT INTO parents (user_id,phone) VALUES (?,?)", [$uid, $phone], 'is');
            $pid = $db->insertId();
            // auto-link existing students — match ทั้ง 10 หลัก และ 9 หลัก
            $phone9 = ltrim($phone, '0');
            $students = $db->all(
                "SELECT student_id FROM students WHERE parent_phone=? OR parent_phone=?",
                [$phone, $phone9], 'ss'
            );
            foreach ($students as $s) {
                $db->run("INSERT INTO parent_student (parent_id,student_id) VALUES (?,?) ON CONFLICT DO NOTHING",
                    [$pid, $s['student_id']], 'ii');
            }
        }

        if ($role === 'teacher') {
            $dept = trim($body['department'] ?? '');
            $db->run("INSERT INTO teachers (user_id,department) VALUES (?,?)", [$uid, $dept], 'is');
            // เช็ก used_at ซ้ำในคำสั่งเดียว กันสองคนสมัครพร้อมกันด้วยรหัสเดียว
            $claimed = $db->one("UPDATE teacher_codes SET used_by=?, used_at=NOW()
                                 WHERE code=? AND used_at IS NULL RETURNING code", [$uid, $teacherCode]);
            if (!$claimed) DB::fail('รหัสประจำตัวครูไม่ถูกต้องหรือถูกใช้ไปแล้ว', 403);
        }
        return $uid;
    });

    DB::ok(['user_id' => $uid]);
}

function insertStudent(DB $db, int $uid, array $room, string $parentPhone, ?int $studentNo = null): void {
    $db->run("INSERT INTO students (user_id,grade,classroom_id,parent_phone,student_no) VALUES (?,?,?,?,?)",
        [$uid, $room['grade'], $room['classroom_id'], $parentPhone, $studentNo], 'isisi');
    $sid = $db->insertId();
    $parent = $db->one("SELECT parent_id FROM parents WHERE phone=?", [$parentPhone], 's');
    if ($parent) {
        $db->run("INSERT INTO parent_student (parent_id,student_id) VALUES (?,?) ON CONFLICT DO NOTHING",
            [$parent['parent_id'], $sid], 'ii');
    }
}


// ครูสร้างบัญชีนักเรียนทีละหลายคน: dry_run ตรวจอย่างเดียว ไม่งั้นสร้างทั้งหมดหรือไม่สร้างเลย
function handleTeacherCreateStudents(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    $db = DB::get();
    $room = findClassroom($body['classroom_id'] ?? 0);
    $classroomId = (int)$room['classroom_id'];
    if (!$db->one("SELECT 1 WHERE " . teacherScopeSql((string)$classroomId)))
        DB::fail('คุณไม่ได้สอนห้องนี้', 403);

    $input = $body['students'] ?? null;
    if (!is_array($input) || !$input) DB::fail('ไม่มีรายชื่อนักเรียน', 400);
    if (count($input) > STUDENT_IMPORT_MAX) DB::fail('เพิ่มได้ครั้งละไม่เกิน ' . STUDENT_IMPORT_MAX . ' คน', 400);

    $existing = [];
    $usedNos = [];
    foreach ($db->all(
        "SELECT u.full_name, s.parent_phone, s.student_no FROM students s JOIN users u ON u.user_id = s.user_id
         WHERE s.classroom_id=?", [$classroomId], 'i') as $r) {
        $existing[$r['full_name'] . '|' . normalizePhone($r['parent_phone'] ?? '')] = true;
        if ($r['student_no'] !== null) $usedNos[(int)$r['student_no']] = true;
    }

    $students = [];
    $errors = [];
    $seen = [];
    $seenNos = [];
    foreach (array_values($input) as $i => $row) {
        $name = trim(preg_replace('/\s+/u', ' ', (string)($row['full_name'] ?? '')));
        $phone = normalizePhone((string)($row['parent_phone'] ?? ''));
        $no = parseStudentNo($row['student_no'] ?? null);
        $key = $name . '|' . $phone;
        $error = match (true) {
            $name === ''                       => 'ไม่มีชื่อนักเรียน',
            mb_strlen($name) > 100             => 'ชื่อยาวเกิน 100 ตัวอักษร',
            !preg_match('/^0\d{8,9}$/', $phone) => 'เบอร์ผู้ปกครองไม่ถูกต้อง',
            $no === false                      => 'เลขที่ต้องเป็นตัวเลข 1-99',
            isset($seen[$key])                 => 'ชื่อและเบอร์ซ้ำกับอีกแถวในรายชื่อนี้',
            isset($existing[$key])             => 'มีนักเรียนคนนี้ในห้องแล้ว',
            $no && isset($seenNos[$no])        => "เลขที่ $no ซ้ำกับอีกแถวในรายชื่อนี้",
            $no && isset($usedNos[$no])        => "เลขที่ $no มีนักเรียนในห้องนี้ใช้แล้ว",
            default                            => null,
        };
        $seen[$key] = true;
        if ($no) $seenNos[$no] = true;
        $errors[] = $error;
        $students[] = ['full_name' => $name, 'parent_phone' => $phone, 'student_no' => $no ?: null];
    }
    if (!empty($body['dry_run']) || array_filter($errors)) DB::ok(['errors' => $errors, 'accounts' => []]);

    $accounts = $db->transaction(function (DB $db) use ($students, $room) {
        // กันครูสองคนนำเข้าพร้อมกันแล้วได้เลข username ซ้ำ
        $db->run("SELECT pg_advisory_xact_lock(hashtext('student_username_seq'))");
        $next = (int)$db->one(
            "SELECT COALESCE(MAX(substring(username FROM 4)::int), 0) AS m FROM users WHERE username ~ '^stu[0-9]+$'"
        )['m'];
        $accounts = [];
        foreach ($students as $s) {
            $uname = sprintf('stu%05d', ++$next);
            $pass = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $db->run("INSERT INTO users (username,email,password,role,full_name) VALUES (?,?,?,'student',?)",
                [$uname, "$uname@student.kidlearn.local", password_hash($pass, PASSWORD_BCRYPT), $s['full_name']], 'ssss');
            insertStudent($db, $db->insertId(), $room, $s['parent_phone'], $s['student_no']);
            $accounts[] = ['student_no' => $s['student_no'], 'full_name' => $s['full_name'], 'username' => $uname, 'password' => $pass];
        }
        return $accounts;
    });
    logAudit('create', 'student_accounts', (string)$room['classroom_id'],
        'สร้างบัญชีนักเรียน ' . count($accounts) . ' คน ห้อง ' . $room['grade'] . '/' . $room['room_no']);
    DB::ok(['errors' => $errors, 'accounts' => $accounts]);
}

function handleMe(): never {
    auth();
    ensureClassroomSchema();
    $user = DB::get()->one(
        "SELECT u.user_id, u.username, u.email, u.role, u.full_name, u.avatar_url, u.created_at, u.updated_at,
                s.student_id, s.grade, s.parent_phone, s.classroom_id, c.room_no, s.student_no,
                p.parent_id, p.phone,
                t.teacher_id, t.department,
                o.officer_id, o.permissions as officer_permissions,
                e.executive_id, e.title as executive_title, e.permissions as executive_permissions
         FROM users u
         LEFT JOIN students s ON s.user_id = u.user_id
         LEFT JOIN classrooms c ON c.classroom_id = s.classroom_id
         LEFT JOIN parents  p ON p.user_id = u.user_id
         LEFT JOIN teachers t ON t.user_id = u.user_id
         LEFT JOIN officers o ON o.user_id = u.user_id
         LEFT JOIN executives e ON e.user_id = u.user_id
         WHERE u.user_id=?", [myId()], 'i'
    );
    if (!$user) DB::fail('ไม่พบผู้ใช้', 404);

    if ($user['role'] === 'parent' && $user['parent_id']) {
        $kids = DB::get()->all("SELECT student_id FROM parent_student WHERE parent_id=?",
            [$user['parent_id']], 'i');
        $user['children'] = array_column($kids, 'student_id');
    } else {
        $user['children'] = [];
    }
    DB::ok($user);
}

function storagePublicPrefix(string $bucket = IMAGE_BUCKET): string {
    return rtrim((string)envValue('SUPABASE_URL', ''), '/') . "/storage/v1/object/public/{$bucket}/";
}

// ลบไฟล์ใน bucket แล้วลบแถวใน image_assets ถ้าลบไฟล์ไม่สำเร็จจะเก็บแถวไว้ ไฟล์ที่ค้างจึงยังตามหาได้
function storageDeleteImages(array $paths, string $bucket = IMAGE_BUCKET): void {
    $paths = array_values($paths);
    $base = rtrim((string)envValue('SUPABASE_URL', ''), '/');
    $key  = (string)envValue('SUPABASE_SERVICE_ROLE_KEY', '');
    if (!$paths || $base === '' || $key === '') return;

    $ch = curl_init("{$base}/storage/v1/object/{$bucket}");
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'DELETE',
        CURLOPT_POSTFIELDS     => jsonEncodeSafe(['prefixes' => $paths]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => ["apikey: {$key}", "Authorization: Bearer {$key}", 'Content-Type: application/json'],
    ]);
    $response = curl_exec($ch);
    $status   = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($response === false || $status >= 300) {
        error_log("[KidLearn] storage delete failed ({$status}): " . (is_string($response) ? $response : ''));
        return;
    }
    DB::get()->run("DELETE FROM image_assets WHERE storage_path = ANY(?::text[])", [textArrayLiteral($paths)]);
}

function storageUploadImage(string $path, string $bytes, string $mime, string $bucket = IMAGE_BUCKET): string {
    $base = rtrim((string)envValue('SUPABASE_URL', ''), '/');
    $key  = (string)envValue('SUPABASE_SERVICE_ROLE_KEY', '');
    if ($base === '' || $key === '') DB::fail('ยังไม่ได้ตั้งค่า SUPABASE_URL หรือ SUPABASE_SERVICE_ROLE_KEY ในไฟล์ .env', 500);

    $ch = curl_init("{$base}/storage/v1/object/{$bucket}/{$path}");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $bytes,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            "apikey: {$key}",
            "Authorization: Bearer {$key}",
            "Content-Type: {$mime}",
            'Cache-Control: max-age=31536000',
            'x-upsert: false',
        ],
    ]);
    $response = curl_exec($ch);
    $status   = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error    = curl_error($ch);
    curl_close($ch);
    if ($response === false || $status >= 300) {
        error_log("[KidLearn] storage upload failed ({$status}): " . (is_string($response) ? $response : $error));
        DB::fail('อัปโหลดไฟล์ไปยัง Supabase ไม่สำเร็จ กรุณาลองใหม่อีกครั้ง', 502);
    }
    return storagePublicPrefix($bucket) . $path;
}

function handleUploadImage(): never {
    global $body;
    auth();
    $purpose = in_array($body['purpose'] ?? '', ['game', 'lesson'], true) ? $body['purpose'] : 'avatar';
    if ($purpose !== 'avatar') authRole('teacher', 'admin', 'officer');

    if (!preg_match('#^data:image/[\w.+-]+;base64,(.+)$#s', (string)($body['data_url'] ?? ''), $m)) {
        DB::fail('ไฟล์รูปภาพไม่ถูกต้อง', 400);
    }
    $bytes = base64_decode($m[1], true);
    if ($bytes === false || $bytes === '') DB::fail('ไฟล์รูปภาพไม่ถูกต้อง', 400);
    if (strlen($bytes) > IMAGE_MAX_BYTES) DB::fail('รูปภาพต้องมีขนาดไม่เกิน 5 MB', 413);

    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $ext  = IMAGE_EXTENSIONS[$mime] ?? null;
    if (!$ext) DB::fail('รองรับเฉพาะไฟล์ PNG, JPG, GIF และ WEBP', 415);

    $id   = myId();
    $path = sprintf('%s/%d/%s.%s', $purpose, $id, bin2hex(random_bytes(16)), $ext);
    $url  = storageUploadImage($path, $bytes, $mime);

    $db = DB::get();
    $asset = $db->one(
        "INSERT INTO image_assets (bucket_id, storage_path, original_filename, mime_type, byte_size, uploaded_by)
         VALUES (?,?,?,?,?,?) RETURNING image_id",
        [IMAGE_BUCKET, $path, mb_substr((string)($body['filename'] ?? ''), 0, 255), $mime, strlen($bytes), $id]
    );
    if ($purpose === 'avatar') {
        $db->run("UPDATE users SET avatar_url=? WHERE user_id=?", [$url, $id], 'si');
        $_SESSION['user']['avatar_url'] = $url;
    }
    DB::ok(['url' => $url, 'image_id' => $asset['image_id'] ?? null]);
}

// อัปโหลดทันทีที่ครูเลือกไฟล์ แต่ผูกกับบทเรียนตอนบันทึก (handleSaveLesson ตรวจว่าเป็นไฟล์ที่ครูคนนี้อัปโหลดเอง)
function handleUploadLessonFile(): never {
    global $body;
    authRole('teacher', 'admin', 'officer');
    if (!preg_match('#^data:[^;,]*(?:;[^,]*)?;base64,(.+)$#s', (string)($body['data_url'] ?? ''), $m)) DB::fail('ไฟล์ไม่ถูกต้อง', 400);
    $bytes = base64_decode($m[1], true);
    if ($bytes === false || $bytes === '') DB::fail('ไฟล์ไม่ถูกต้อง', 400);
    if (strlen($bytes) > LESSON_FILE_MAX_BYTES) DB::fail('ไฟล์ต้องมีขนาดไม่เกิน 10 MB', 413);

    $name = trim(mb_substr((string)($body['filename'] ?? ''), 0, 200)) ?: 'ไฟล์ประกอบบทเรียน';
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    // libmagic บางรุ่นมองไฟล์ Office แบบใหม่เป็น zip ธรรมดา จึงใช้นามสกุลจากชื่อไฟล์ช่วยตัดสินเฉพาะกรณีนี้
    if ($mime === 'application/zip' || $mime === 'application/octet-stream') {
        $byName = array_search(strtolower(pathinfo($name, PATHINFO_EXTENSION)), LESSON_FILE_EXTENSIONS, true);
        if ($byName && str_contains($byName, 'openxmlformats') && str_starts_with($bytes, "PK\x03\x04")) $mime = $byName;
    }
    $ext = LESSON_FILE_EXTENSIONS[$mime] ?? null;
    if (!$ext) DB::fail('รองรับเฉพาะไฟล์ PDF, Word, PowerPoint, Excel และข้อความ (.txt)', 415);

    $id = myId();
    $path = sprintf('lesson-file/%d/%s.%s', $id, bin2hex(random_bytes(16)), $ext);
    storageUploadImage($path, $bytes, $mime, LESSON_FILE_BUCKET);
    DB::get()->run(
        "INSERT INTO image_assets (bucket_id, storage_path, original_filename, mime_type, byte_size, uploaded_by) VALUES (?,?,?,?,?,?)",
        [LESSON_FILE_BUCKET, $path, $name, $mime, strlen($bytes), $id]);
    DB::ok(['file' => lessonFile(['path' => $path, 'name' => $name, 'size' => strlen($bytes)])]);
}

function handleUpdateProfile(): never {
    global $body;
    auth();
    $db   = DB::get();
    $id   = myId();
    $role = myRole();
    $name  = trim($body['full_name'] ?? '');
    $email = trim($body['email']     ?? '');
    if (!$name || !$email) DB::fail('กรุณากรอกข้อมูลให้ครบ', 400);

    if ($role === 'parent' && trim($body['phone'] ?? '') !== '') setParentPhone($id, $body['phone']);

    $db->run("UPDATE users SET full_name=?,email=? WHERE user_id=?", [$name, $email, $id], 'ssi');
    $accountDates = $db->one("SELECT created_at, updated_at FROM users WHERE user_id=?", [$id], 'i');

    if ($role === 'teacher') {
        $dept = trim($body['department'] ?? '');
        $db->run("UPDATE teachers SET department=? WHERE user_id=?", [$dept, $id], 'si');
    }

    // อัปเดต session
    $_SESSION['user']['full_name'] = $name;
    DB::ok(['created_at' => $accountDates['created_at'] ?? null, 'updated_at' => $accountDates['updated_at'] ?? null]);
}

// ขั้นแรกของการเปลี่ยนรหัสผ่าน: ยืนยันรหัสเดิมแล้วส่ง OTP ไปที่อีเมลของบัญชี
function handleRequestPasswordOtp(): never {
    global $body;
    auth();
    $old = $body['old_password'] ?? '';
    if (!$old) DB::fail('กรุณากรอกรหัสผ่านปัจจุบัน', 400);
    $user = DB::get()->one("SELECT user_id, email, full_name, password FROM users WHERE user_id=?", [myId()], 'i');
    if (!password_verify($old, $user['password'])) DB::fail('รหัสผ่านปัจจุบันไม่ถูกต้อง', 400);
    if (!smtpConfigured()) DB::fail('ระบบยังไม่ได้ตั้งค่าการส่งอีเมล กรุณาติดต่อผู้ดูแลระบบ', 503);
    $status = issuePasswordOtp($user, 'เปลี่ยนรหัสผ่าน');
    if ($status === 'cooldown') DB::fail('เพิ่งส่งรหัสไปแล้ว กรุณารอ 1 นาทีก่อนขอใหม่', 429);
    if ($status === 'failed') DB::fail('ส่งอีเมลไม่สำเร็จ กรุณาลองใหม่อีกครั้ง', 502);
    DB::ok(['email' => maskEmail($user['email'])]);
}

function handleChangePassword(): never {
    global $body;
    auth();
    $old = $body['old_password'] ?? '';
    $new = $body['new_password'] ?? '';
    $otp = trim((string)($body['otp'] ?? ''));
    if (!$old || !$new || !$otp) DB::fail('กรุณากรอกรหัสผ่านและรหัส OTP ให้ครบ', 400);
    if (strlen($new) < 6) DB::fail('รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร', 400);
    $user = DB::get()->one("SELECT password FROM users WHERE user_id=?", [myId()], 'i');
    if (!password_verify($old, $user['password'])) DB::fail('รหัสผ่านเดิมไม่ถูกต้อง', 400);
    if (!consumePasswordOtp(myId(), $otp)) DB::fail('รหัส OTP ไม่ถูกต้องหรือหมดอายุแล้ว', 400);
    DB::get()->run("UPDATE users SET password=? WHERE user_id=?",
        [password_hash($new, PASSWORD_BCRYPT), myId()], 'si');
    $updatedAt = DB::get()->one("SELECT updated_at FROM users WHERE user_id=?", [myId()], 'i')['updated_at'] ?? null;
    DB::ok(['updated_at' => $updatedAt]);
}

// ============================================================
// SCORES
// ============================================================

function handleSubjects(): never {
    auth();
    DB::ok(['subjects' => DB::get()->all("SELECT * FROM subjects ORDER BY order_no")]);
}

function handleScores(): never {
    auth();
    $db        = DB::get();
    $studentId = (int)($_GET['student_id'] ?? 0);

    if (myRole() === 'student') {
        // นักเรียนดูคะแนนตัวเอง
        $st = $db->one("SELECT student_id FROM students WHERE user_id=?", [myId()], 'i');
        if (!$st) DB::fail('ไม่พบข้อมูลนักเรียน', 403);
        $studentId = (int)$st['student_id'];
    } elseif (myRole() === 'parent') {
        assertParentOf($studentId);
    }
    // teacher/admin ส่ง student_id มาตรงๆ ไม่ต้อง convert

    // รองรับ filter subject_id (ครูกรองตามวิชา)
    $subjectId = (int)($_GET['subject_id'] ?? 0);

    $where  = 'WHERE 1=1';
    $params = [];
    $types  = '';
    if ($studentId) { $where .= ' AND sc.student_id=?'; $params[] = $studentId; $types .= 'i'; }
    if ($subjectId) { $where .= ' AND sub.subject_id=?'; $params[] = $subjectId; $types .= 'i'; }
    $where .= ' AND ' . teacherScopeSql('st.classroom_id', 'sub.subject_id');

    $scores = $db->all(
        "SELECT sc.score_id, sc.student_id, sc.score,
                100 AS max_score,
                sc.lesson_no, sc.time_spent, sc.played_at,
                g.game_id, g.name AS game_name, g.game_type, g.level,
                sub.subject_id, sub.name AS subject_name, sub.color AS subject_color,
                u.full_name AS student_name, st.grade
         FROM scores sc
         JOIN students st  ON st.student_id = sc.student_id
         JOIN users    u   ON u.user_id     = st.user_id
         LEFT JOIN games    g   ON g.game_id     = sc.game_id
         LEFT JOIN subjects sub ON sub.subject_id = g.subject_id
         $where ORDER BY sc.played_at DESC LIMIT 300",
        $params, $types ?: ''
    );
    DB::ok(['scores' => $scores]);
}

// ============================================================
// PARENT / CHILDREN
// ============================================================

function handleMyChildren(): never {
    authRole('parent');
    ensureClassroomSchema();
    $p = DB::get()->one("SELECT parent_id FROM parents WHERE user_id=?", [myId()], 'i');
    if (!$p) DB::ok(['children' => []]);

    $kids = DB::get()->all(
        "SELECT u.user_id, u.full_name, st.grade, st.student_id, st.student_no, c.room_no,
                COALESCE(pr.avg_score, 0)   AS avg_score,
                COALESCE(pr.total_plays, 0) AS total_plays,
                (SELECT COUNT(*) FROM scores sc WHERE sc.student_id = st.student_id) AS total_games
         FROM parent_student ps
         JOIN students st ON st.student_id = ps.student_id
         JOIN users    u  ON u.user_id     = st.user_id
         LEFT JOIN classrooms c ON c.classroom_id = st.classroom_id
         LEFT JOIN (
             SELECT student_id, ROUND(AVG(best_score), 1) AS avg_score, SUM(play_count) AS total_plays
             FROM (" . gameScoresSql() . ") gs GROUP BY student_id
         ) pr ON pr.student_id = st.student_id
         WHERE ps.parent_id=?",
        [$p['parent_id']], 'i'
    );
    DB::ok(['children' => $kids]);
}

// auto-link: parent เรียกเองเพื่อ sync บุตรหลานที่กรอกเบอร์ตรงกัน
function handleAutoLink(): never {
    authRole('parent');
    $db = DB::get();
    $p  = $db->one("SELECT parent_id, phone FROM parents WHERE user_id=?", [myId()], 'i');
    if (!$p) DB::ok(['linked' => 0]);

    $phone  = normalizePhone($p['phone'] ?? '');
    $phone9 = ltrim($phone, '0');

    $students = $db->all(
        "SELECT student_id FROM students WHERE parent_phone=? OR parent_phone=?",
        [$phone, $phone9], 'ss'
    );
    $linked = 0;
    foreach ($students as $s) {
        $db->run("INSERT INTO parent_student (parent_id,student_id) VALUES (?,?) ON CONFLICT DO NOTHING",
            [$p['parent_id'], $s['student_id']], 'ii');
        if ($db->affected() > 0) $linked++;
    }
    DB::ok(['linked' => $linked]);
}

function handleUnlinkChild(): never {
    global $body;
    authRole('parent');
    $sid = (int)($body['student_id'] ?? 0);
    if (!$sid) DB::fail('ต้องส่ง student_id', 400);
    $p = DB::get()->one("SELECT parent_id FROM parents WHERE user_id=?", [myId()], 'i');
    if ($p) DB::get()->run("DELETE FROM parent_student WHERE parent_id=? AND student_id=?",
        [$p['parent_id'], $sid], 'ii');
    DB::ok();
}

// ============================================================
// RECOMMENDATIONS
// ============================================================

// ============================================================
// TEACHER
// ============================================================

function handleTeacherStats(): never {
    authRole('teacher', 'admin', 'officer');
    $db = DB::get();
    $stats = $db->all("SELECT sub.subject_id, sub.name AS subject_name, sub.color AS subject_color,
                     sub.icon,
                     COUNT(DISTINCT sc.student_id)        AS student_count,
                     COALESCE(SUM(sc.play_count), 0)      AS total_plays,
                     ROUND(AVG(sc.best_score), 1)         AS avg_score,
                     MAX(sc.best_score)                   AS best_score
              FROM subjects sub
              LEFT JOIN games g ON g.subject_id = sub.subject_id
              LEFT JOIN (" . gameScoresSql() . ") sc ON sc.game_id = g.game_id
                   AND " . teacherScopeSql('(SELECT st.classroom_id FROM students st WHERE st.student_id = sc.student_id)', 'sub.subject_id') . "
              WHERE " . (myRole() === 'teacher'
                  ? "EXISTS (SELECT 1 FROM teacher_assignments ta WHERE ta.teacher_user_id = " . myId() . " AND (ta.subject_id IS NULL OR ta.subject_id = sub.subject_id))"
                  : 'TRUE') . "
              GROUP BY sub.subject_id, sub.name, sub.color, sub.icon
              ORDER BY sub.subject_id");
    $total = $db->one("SELECT COUNT(*) AS c FROM students st JOIN users u ON u.user_id = st.user_id
                       WHERE u.is_active=TRUE AND " . teacherScopeSql('st.classroom_id'));
    DB::ok(['subjects' => $stats, 'total_students' => (int)$total['c']]);
}

function handleAllStudents(): never {
    authRole('teacher', 'admin', 'officer');
    ensureClassroomSchema();
    $db       = DB::get();
    $students = $db->all(
        "SELECT u.user_id, st.student_id, st.student_no, u.full_name, st.grade, st.classroom_id, c.room_no,
                COALESCE(SUM(sc.play_count), 0) AS games_played,
                ROUND(AVG(sc.best_score), 1) AS avg_score,
                MAX(sc.last_played)          AS last_active
         FROM students st
         JOIN users u ON u.user_id=st.user_id
         LEFT JOIN classrooms c ON c.classroom_id=st.classroom_id
         LEFT JOIN (" . gameScoresSql() . ") sc ON sc.student_id=st.student_id
              AND " . teacherScopeSql('st.classroom_id', '(SELECT g.subject_id FROM games g WHERE g.game_id = sc.game_id)') . "
         WHERE u.is_active=TRUE AND " . teacherScopeSql('st.classroom_id') . "
         GROUP BY u.user_id, st.student_id, st.student_no, u.full_name, st.grade, st.classroom_id, c.room_no
         ORDER BY st.grade, c.room_no, st.student_no NULLS LAST, u.full_name"
    );
    DB::ok(['students' => $students]);
}

// ============================================================
// 2.0 จัดการข้อมูลผู้ใช้ (admin)
// ============================================================
function resolveStudentScope(int $requestedStudentId = 0): int {
    $db = DB::get();
    if (myRole() === 'student') {
        $st = $db->one("SELECT student_id FROM students WHERE user_id=?", [myId()], 'i');
        return (int)($st['student_id'] ?? 0);
    }
    if (myRole() === 'parent') {
        $p = $db->one("SELECT parent_id FROM parents WHERE user_id=?", [myId()], 'i');
        if (!$p) return 0;
        if (!$requestedStudentId) {
            $first = $db->one("SELECT student_id FROM parent_student WHERE parent_id=? ORDER BY student_id LIMIT 1", [$p['parent_id']], 'i');
            return (int)($first['student_id'] ?? 0);
        }
        $link = $db->one("SELECT 1 FROM parent_student WHERE parent_id=? AND student_id=?", [$p['parent_id'], $requestedStudentId], 'ii');
        return $link ? $requestedStudentId : 0;
    }
    return teacherCanSeeStudent($requestedStudentId) ? $requestedStudentId : 0;
}

function handleStudentPlans(): never {
    authRole('student', 'parent', 'teacher', 'admin');
    $db = DB::get();
    $studentId = resolveStudentScope((int)($_GET['student_id'] ?? 0));
    if (!$studentId) DB::fail('ไม่พบ student_id', 404);
    $plans = $db->all(
        "SELECT lp.plan_id, lp.title, lp.description, lp.week_start, lp.due_at, lp.status,
                lpi.item_id, lpi.game_id, lpi.lesson_no, lpi.target_score, lpi.sort_order,
                g.name AS game_name, g.icon AS game_icon, sub.name AS subject_name,
                COALESCE(best.best_score, 0) AS best_score
         FROM learning_plans lp
         LEFT JOIN learning_plan_items lpi ON lpi.plan_id = lp.plan_id
         LEFT JOIN games g ON g.game_id = lpi.game_id
         LEFT JOIN subjects sub ON sub.subject_id = g.subject_id
         LEFT JOIN (" . gameScoresSql('sc.student_id=?') . ") best ON best.student_id = lp.student_id AND best.game_id = lpi.game_id
         WHERE lp.student_id=?
         ORDER BY lp.week_start DESC, lp.plan_id DESC, lpi.sort_order ASC",
        [$studentId, $studentId], 'ii'
    );
    DB::ok(['plans' => $plans]);
}

function handleCreatePlan(): never {
    global $body;
    authRole('teacher', 'admin');
    $db = DB::get();
    $studentId = (int)($body['student_id'] ?? 0);
    $title = trim((string)($body['title'] ?? 'แผนรายสัปดาห์'));
    $description = trim((string)($body['description'] ?? ''));
    $weekStart = trim((string)($body['week_start'] ?? date('Y-m-d')));
    $dueAt = trim((string)($body['due_at'] ?? ''));
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];
    if (!$studentId || !$items) DB::fail('ต้องมี student_id และรายการเกม', 400);

    $db->run(
        "INSERT INTO learning_plans (student_id, teacher_user_id, title, description, week_start, due_at, status)
         VALUES (?,?,?,?,?,?, 'active')",
        [$studentId, myId(), $title, $description, $weekStart, $dueAt ?: null],
        'iissss'
    );
    $planId = $db->insertId();

    $sortOrder = 1;
    foreach ($items as $item) {
        if (!is_array($item) || empty($item['game_id'])) continue;
        $db->run(
            "INSERT INTO learning_plan_items (plan_id, game_id, lesson_no, target_score, sort_order)
             VALUES (?,?,?,?,?)",
            [$planId, (int)$item['game_id'], (int)($item['lesson_no'] ?? 1), (int)($item['target_score'] ?? 80), $sortOrder++],
            'iiiii'
        );
    }

    createParentNotification($studentId, 'มีแผนการเรียนใหม่', 'ครูได้มอบหมายแผนรายสัปดาห์ใหม่ให้แล้ว', 'info', '', 'plan_' . $planId);
    logAudit('plan_created', 'learning_plan', (string)$planId, $title, ['student_id' => $studentId, 'item_count' => count($items)]);
    try { refreshStudentNotifications($studentId); } catch (Exception $e) {}

    DB::ok(['plan_id' => $planId]);
}

function createParentNotificationUnique(int $studentId, string $title, string $message, string $type = 'info', string $icon = '', string $eventKey = ''): void {
    $db = DB::get();
    $parents = $db->all(
        "SELECT p.parent_id
         FROM parent_student ps
         JOIN parents p ON p.parent_id = ps.parent_id
         WHERE ps.student_id=?",
        [$studentId], 'i'
    );

    foreach ($parents as $parent) {
        if ($eventKey !== '') {
            $exists = $db->one(
                "SELECT notif_id FROM parent_notifications WHERE parent_id=? AND student_id=? AND event_key=? LIMIT 1",
                [$parent['parent_id'], $studentId, $eventKey],
                'iis'
            );
            if ($exists) {
                $db->run(
                    "UPDATE parent_notifications
                    SET title=?, message=?, notif_type=?, ico=?, created_at=NOW(), is_read=FALSE
                     WHERE notif_id=?",
                    [$title, $message, $type, $icon, $exists['notif_id']],
                    'ssssi'
                );
                continue;
            }
        }

        $db->run(
            "INSERT INTO parent_notifications (parent_id, student_id, ico, title, message, notif_type, event_key)
             VALUES (?,?,?,?,?,?,?)",
            [$parent['parent_id'], $studentId, $icon, $title, $message, $type, $eventKey ?: null],
            'iisssss'
        );
    }
}

function refreshStudentNotifications(int $studentId): void {
    $db = DB::get();
    $recent = $db->all(
        // เทียบเฉพาะด่านเดียวกับครั้งล่าสุด คะแนนที่ลดลงเพราะขึ้นด่านที่ยากกว่าไม่ใช่สัญญาณที่ต้องเตือน
        "SELECT score, played_at FROM scores
         WHERE student_id=? AND level = (SELECT level FROM scores WHERE student_id=? ORDER BY played_at DESC LIMIT 1)
         ORDER BY played_at DESC LIMIT 10",
        [$studentId, $studentId], 'ii'
    );
    if ($recent) {
        $recentAvg = array_sum(array_map(fn($r) => (int)$r['score'], array_slice($recent, 0, 5))) / max(1, count(array_slice($recent, 0, 5)));
        $olderChunk = array_slice($recent, 5, 5);
        $olderAvg = $olderChunk ? (array_sum(array_map(fn($r) => (int)$r['score'], $olderChunk)) / count($olderChunk)) : null;
        if ($olderAvg !== null && ($olderAvg - $recentAvg) >= 15) {
            createParentNotificationUnique(
                $studentId,
                'คะแนนมีแนวโน้มลดลง',
                'ผลเล่นล่าสุดลดลงจากช่วงก่อนหน้าอย่างเห็นได้ชัด ควรช่วยทบทวนเป็นพิเศษ',
                'warn',
                '',
                'score_drop'
            );
        }
    }

    $activePlan = $db->one(
        "SELECT lp.plan_id, lp.title,
                COUNT(lpi.item_id) AS total_items,
                SUM(CASE WHEN COALESCE(best.best_score, 0) >= lpi.target_score THEN 1 ELSE 0 END) AS completed_items
         FROM learning_plans lp
         LEFT JOIN learning_plan_items lpi ON lpi.plan_id = lp.plan_id
         LEFT JOIN (" . gameScoresSql('sc.student_id=?') . ") best ON best.student_id = lp.student_id AND best.game_id = lpi.game_id
         WHERE lp.student_id=? AND lp.status='active'
         GROUP BY lp.plan_id
         ORDER BY lp.week_start DESC, lp.plan_id DESC
         LIMIT 1",
        [$studentId, $studentId], 'ii'
    );

    if ($activePlan && (int)$activePlan['total_items'] > 0 && (int)$activePlan['completed_items'] >= (int)$activePlan['total_items']) {
        createParentNotificationUnique(
            $studentId,
            'ทำเป้าหมายครบแล้ว',
            'นักเรียนทำแผน "' . $activePlan['title'] . '" ครบแล้ว',
            'praise',
            '',
            'plan_complete_' . $activePlan['plan_id']
        );
        $db->run("UPDATE learning_plans SET status='completed' WHERE plan_id=?", [$activePlan['plan_id']], 'i');
    }
}

function handleCreatePlanV2(): never {
    global $body;
    authRole('teacher', 'admin');
    $db = DB::get();

    if (isset($body['student_ids'])) {
        DB::fail('ระบบนี้มอบหมายแผนได้ทีละนักเรียน 1 คนเท่านั้น', 400);
    }

    $studentId = (int)($body['student_id'] ?? 0);
    $title = trim((string)($body['title'] ?? 'แผนรายสัปดาห์'));
    $description = trim((string)($body['description'] ?? ''));
    $weekStart = trim((string)($body['week_start'] ?? date('Y-m-d')));
    $dueAt = trim((string)($body['due_at'] ?? ''));
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];
    if (!$studentId || !$items) DB::fail('ต้องมี student_id และรายการเกม', 400);

    $student = $db->one(
        "SELECT st.student_id, u.full_name
         FROM students st JOIN users u ON u.user_id = st.user_id
         WHERE st.student_id=?",
        [$studentId], 'i'
    );
    if (!$student) DB::fail('ไม่พบนักเรียนที่เลือก', 404);

    $db->run(
        "INSERT INTO learning_plans (student_id, teacher_user_id, title, description, week_start, due_at, status)
         VALUES (?,?,?,?,?,?, 'active')",
        [$studentId, myId(), $title, $description, $weekStart, $dueAt ?: null],
        'iissss'
    );
    $planId = $db->insertId();

    $sortOrder = 1;
    foreach ($items as $item) {
        if (!is_array($item) || empty($item['game_id'])) continue;
        $db->run(
            "INSERT INTO learning_plan_items (plan_id, game_id, lesson_no, target_score, sort_order)
             VALUES (?,?,?,?,?)",
            [$planId, (int)$item['game_id'], (int)($item['lesson_no'] ?? 1), (int)($item['target_score'] ?? 80), $sortOrder++],
            'iiiii'
        );
    }

    createParentNotificationUnique(
        $studentId,
        'มีแผนการเรียนใหม่',
        'ครูได้มอบหมายแผน "' . $title . '" ให้กับ ' . $student['full_name'],
        'info',
        '',
        'plan_' . $planId
    );
    logAudit('plan_created', 'learning_plan', (string)$planId, $title, ['student_id' => $studentId, 'item_count' => count($items)]);

    DB::ok(['plan_id' => $planId]);
}

function handleHealthCheck(): never {
    $db = DB::get();
    $dbCheck = $db->one("SELECT 1 AS ok");
    DB::ok([
        'status' => 'healthy',
        'db' => (bool)($dbCheck['ok'] ?? false),
        'checks' => [
            'database' => (bool)($dbCheck['ok'] ?? false),
        ],
        'timestamp' => date('c'),
    ]);
}

function handleReportV2(): never {
    authRole('admin');
    $db   = DB::get();
    $type = $_GET['type'] ?? 'summary';

    if ($type === 'engagement') {
        $rows = $db->all(
            "SELECT DATE(sc.played_at) AS day,
                    COUNT(*) AS plays,
                    ROUND(AVG(sc.score),1) AS avg_score,
                    ROUND(AVG(sc.time_spent),1) AS avg_time,
                    COUNT(DISTINCT sc.student_id) AS active_students
             FROM scores sc
             WHERE sc.played_at >= NOW() - INTERVAL '30 days'
             GROUP BY DATE(sc.played_at)
             ORDER BY day ASC"
        );
        DB::ok(['engagement' => $rows]);
    }

    if ($type === 'at_risk') {
        $rows = $db->all(
            "SELECT * FROM (
                SELECT u.full_name, st.grade, st.student_id, st.student_no, c.room_no,
                       ROUND(AVG(sc.best_score),1) AS avg_score,
                       MAX(sc.last_played) AS last_active,
                       COALESCE(MIN(sm.mastery_score), 0) AS weakest_mastery,
                       COALESCE(DATE_PART('day', NOW() - MAX(sc.last_played)), 999999) AS inactive_days
                FROM students st
                JOIN users u ON u.user_id = st.user_id
                LEFT JOIN classrooms c ON c.classroom_id = st.classroom_id
                LEFT JOIN (" . gameScoresSql() . ") sc ON sc.student_id = st.student_id
                LEFT JOIN student_mastery sm ON sm.student_id = st.student_id
                GROUP BY st.student_id, u.user_id, c.classroom_id
             ) risk
             WHERE avg_score < 60 OR inactive_days >= 7 OR weakest_mastery < 60
             ORDER BY inactive_days DESC, weakest_mastery ASC, avg_score ASC NULLS FIRST
             LIMIT 100"
        );
        DB::ok(['students' => $rows]);
    }

    if ($type === 'mastery') {
        $rows = $db->all(
            "SELECT sub.name AS subject_name, sm.skill_name,
                    ROUND(AVG(sm.mastery_score),1) AS avg_mastery,
                    COUNT(*) AS student_count
             FROM student_mastery sm
             JOIN subjects sub ON sub.subject_id = sm.subject_id
             GROUP BY sub.subject_id, sm.skill_name
             ORDER BY avg_mastery ASC, sub.subject_id ASC"
        );
        DB::ok(['mastery' => $rows]);
    }

    if ($type === 'plans') {
        $rows = $db->all(
            "SELECT lp.plan_id, lp.title, lp.week_start, lp.due_at, lp.status,
                    u.full_name AS student_name,
                    COUNT(lpi.item_id) AS total_items,
                    SUM(CASE WHEN COALESCE(best.best_score, 0) >= lpi.target_score THEN 1 ELSE 0 END) AS completed_items
             FROM learning_plans lp
             JOIN students st ON st.student_id = lp.student_id
             JOIN users u ON u.user_id = st.user_id
             LEFT JOIN learning_plan_items lpi ON lpi.plan_id = lp.plan_id
             LEFT JOIN (" . gameScoresSql() . ") best ON best.student_id = lp.student_id AND best.game_id = lpi.game_id
             GROUP BY lp.plan_id, u.user_id
             ORDER BY lp.created_at DESC"
        );
        DB::ok(['plans' => $rows]);
    }

    if ($type === 'notifications') {
        $rows = $db->all(
            "SELECT notif_type, COUNT(*) AS total, SUM(CASE WHEN is_read=FALSE THEN 1 ELSE 0 END) AS unread
             FROM parent_notifications
             GROUP BY notif_type
             ORDER BY total DESC"
        );
        DB::ok(['notifications' => $rows]);
    }

    handleReport();
}

function handleAdminUsers(): never {
    authRole('admin');
    ensureClassroomSchema();
    $db   = DB::get();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = 50;
    $offset = ($page - 1) * $limit;
    $role   = $_GET['role'] ?? '';
    $search = $_GET['search'] ?? '';

    $where = 'WHERE 1=1';
    $params = []; $types = '';
    [$dateSql] = accountDateFilter('u.created_at');
    $where .= $dateSql;
    if ($role)   { $where .= ' AND u.role=?';          $params[] = $role;   $types .= 's'; }
    if ($search) { $where .= ' AND (u.full_name LIKE ? OR u.username LIKE ?)';
                   $s = "%$search%"; $params[] = $s; $params[] = $s; $types .= 'ss'; }

    $users = $db->all("SELECT u.user_id, u.username, u.full_name, u.email, u.role,
            u.is_active, u.created_at, u.updated_at,
            COALESCE(s.grade,'—') AS grade, c.room_no, s.student_no,
            COALESCE(p.phone,'—') AS phone,
            COALESCE(t.department,'—') AS department
        FROM users u
        LEFT JOIN students s ON s.user_id=u.user_id
        LEFT JOIN classrooms c ON c.classroom_id=s.classroom_id
        LEFT JOIN parents  p ON p.user_id=u.user_id
        LEFT JOIN teachers t ON t.user_id=u.user_id
        $where ORDER BY u.created_at DESC LIMIT $limit OFFSET $offset",
        $params, $types ?: '');
    $total = $db->one("SELECT COUNT(*) AS c FROM users u $where", $params, $types ?: '');
    DB::ok(['users' => $users, 'total' => (int)($total['c'] ?? 0), 'page' => $page]);
}

function handleAdminToggleUser(): never {
    global $body;
    authRole('admin');
    $uid = (int)($body['user_id'] ?? 0);
    if (!$uid || $uid === myId()) DB::fail('ไม่สามารถดำเนินการได้', 400);
    // สลับค่าใน SQL: PDO ส่ง false เป็น '' ซึ่ง PostgreSQL ไม่รับเป็น BOOLEAN
    $u = DB::get()->one("UPDATE users SET is_active = NOT is_active WHERE user_id=? RETURNING is_active", [$uid], 'i');
    if (!$u) DB::fail('ไม่พบผู้ใช้', 404);
    DB::ok(['is_active' => (bool)$u['is_active']]);
}

function handleAdminDeleteUser(): never {
    global $body;
    authRole('admin');
    $uid = (int)($body['user_id'] ?? 0);
    if (!$uid || $uid === myId()) DB::fail('ไม่สามารถลบตัวเองได้', 400);
    DB::get()->run("DELETE FROM users WHERE user_id=?", [$uid], 'i');
    DB::ok();
}

function handleAdminResetPassword(): never {
    global $body;
    authRole('admin');
    $uid  = (int)($body['user_id'] ?? 0);
    $pass = $body['new_password'] ?? '';
    if (!$uid) DB::fail('ต้องส่ง user_id', 400);
    if (strlen($pass) < 8) DB::fail('New password must be at least 8 characters', 400);
    DB::get()->run("UPDATE users SET password=? WHERE user_id=?",
        [password_hash($pass, PASSWORD_BCRYPT), $uid], 'si');
    DB::ok(['message' => 'รีเซ็ตรหัสผ่านสำเร็จ']);
}

// ============================================================
// 3.0 จัดการวิชา/หลักสูตร (admin/teacher)
// ============================================================
function handleSaveSubject(): never {
    global $body;
    authRole('admin', 'teacher');
    $db   = DB::get();
    $sid  = (int)($body['subject_id'] ?? 0);
    $name = trim($body['name'] ?? '');
    $desc = trim($body['description'] ?? '');
    $icon = trim($body['icon'] ?? '');
    $color = trim($body['color'] ?? '#4CAF50');
    $order = (int)($body['order_no'] ?? 1);
    if (!$name) DB::fail('ต้องใส่ชื่อวิชา', 400);
    if (preg_match('/[<>"&]/', $name)) DB::fail('ชื่อวิชาห้ามมีเครื่องหมาย < > " &', 400);
    addColumnIfMissing('subjects', 'created_by', 'INT REFERENCES users(user_id) ON DELETE SET NULL');
    // teachers may only add subjects, never edit shared ones
    if ($sid && myRole() === 'teacher') DB::fail('Forbidden', 403);
    if ($sid) {
        $db->run("UPDATE subjects SET name=?,description=?,icon=?,color=?,order_no=? WHERE subject_id=?",
            [$name,$desc,$icon,$color,$order,$sid], 'ssssii');
    } else {
        $existing = $db->one("SELECT subject_id FROM subjects WHERE LOWER(name)=LOWER(?)", [$name], 's');
        if ($existing) DB::ok(['subject_id' => (int)$existing['subject_id']]);
        if (!isset($body['order_no'])) $order = (int)$db->one("SELECT COALESCE(MAX(order_no),0)+1 AS n FROM subjects")['n'];
        $db->run("INSERT INTO subjects (name,description,icon,color,order_no,created_by) VALUES (?,?,?,?,?,?)",
            [$name,$desc,$icon,$color,$order,myId()], 'ssssii');
        $sid = $db->insertId();
    }
    DB::ok(['subject_id' => $sid]);
}

function handleDeleteSubject(): never {
    global $body;
    authRole('admin', 'teacher');
    $db  = DB::get();
    $sid = (int)($body['subject_id'] ?? 0);
    addColumnIfMissing('subjects', 'created_by', 'INT REFERENCES users(user_id) ON DELETE SET NULL');
    $s = $db->one("SELECT created_by FROM subjects WHERE subject_id=?", [$sid], 'i');
    if (!$s) DB::fail('ไม่พบวิชา', 404);
    if (myRole() === 'teacher' && (int)$s['created_by'] !== myId()) DB::fail('ลบได้เฉพาะวิชาที่คุณเพิ่มเอง', 403);
    // games cascade into student scores, so never delete a subject that has any
    if ($db->one("SELECT 1 FROM games WHERE subject_id=? LIMIT 1", [$sid], 'i'))
        DB::fail('ลบไม่ได้ เพราะวิชานี้มีเกมหรือคะแนนนักเรียนแล้ว', 409);
    $db->run("DELETE FROM subjects WHERE subject_id=?", [$sid], 'i');
    DB::ok();
}

function handleToggleSubject(): never {
    global $body;
    authRole('admin');
    $sid = (int)($body['subject_id'] ?? 0);
    if (!$sid) DB::fail('ต้องส่ง subject_id', 400);
    $s = DB::get()->one("UPDATE subjects SET is_active = NOT is_active WHERE subject_id=? RETURNING is_active", [$sid], 'i');
    if (!$s) DB::fail('ไม่พบวิชา', 404);
    DB::ok(['is_active' => (bool)$s['is_active']]);
}

// ============================================================
// 4.0 ครูแก้ไขคำถาม-คำตอบในเกม
// ============================================================
// ============================================================
// 8.0 ออกรายงาน (ผู้บริหาร/ครู)
// ============================================================
function handleReport(): never {
    authRole('admin');
    $db   = DB::get();
    $type = $_GET['type'] ?? 'summary';

    if ($type === 'summary') {
        $students = $db->one("SELECT COUNT(*) AS c FROM users WHERE role='student' AND is_active=TRUE");
        $parents  = $db->one("SELECT COUNT(*) AS c FROM users WHERE role='parent'  AND is_active=TRUE");
        $teachers = $db->one("SELECT COUNT(*) AS c FROM users WHERE role='teacher' AND is_active=TRUE");
        $games    = $db->one("SELECT COUNT(*) AS c FROM scores");
        $avgScore = $db->one("SELECT ROUND(AVG(best_score),1) AS a FROM (" . gameScoresSql() . ") gs");
        DB::ok([
            'total_students' => (int)$students['c'],
            'total_parents'  => (int)$parents['c'],
            'total_teachers' => (int)$teachers['c'],
            'total_plays'    => (int)$games['c'],
            'avg_score'      => (float)($avgScore['a'] ?? 0),
        ]);
    }
    if ($type === 'by_subject') {
        $rows = $db->all("SELECT sub.subject_id, sub.name AS subject_name, sub.icon, sub.color,
            COUNT(DISTINCT sc.student_id) AS student_count,
            COALESCE(SUM(sc.play_count), 0) AS total_plays,
            ROUND(AVG(sc.best_score),1) AS avg_score,
            MAX(sc.best_score) AS best_score
            FROM subjects sub
            LEFT JOIN games g ON g.subject_id=sub.subject_id
            LEFT JOIN (" . gameScoresSql() . ") sc ON sc.game_id=g.game_id
            GROUP BY sub.subject_id ORDER BY sub.order_no");
        DB::ok(['subjects' => $rows]);
    }
    if ($type === 'by_student') {
        $rows = $db->all("SELECT u.user_id, u.full_name, st.grade, st.student_no, c.room_no,
            COALESCE(SUM(sc.play_count), 0) AS total_plays,
            ROUND(AVG(sc.best_score),1) AS avg_score,
            MAX(sc.last_played) AS last_active
            FROM students st JOIN users u ON u.user_id=st.user_id
            LEFT JOIN classrooms c ON c.classroom_id=st.classroom_id
            LEFT JOIN (" . gameScoresSql() . ") sc ON sc.student_id=st.student_id
            WHERE u.is_active=TRUE
            GROUP BY st.student_id, u.user_id, c.classroom_id ORDER BY avg_score DESC NULLS LAST LIMIT 100");
        DB::ok(['students' => $rows]);
    }
    if ($type === 'daily') {
        $days = (int)($_GET['days'] ?? 30);
        $rows = $db->all("SELECT DATE(played_at) AS day, COUNT(*) AS plays,
            ROUND(AVG(score),1) AS avg_score,
            COUNT(DISTINCT student_id) AS active_students
            FROM scores WHERE played_at >= NOW() - (CAST(? AS INT) * INTERVAL '1 day')
            GROUP BY DATE(played_at) ORDER BY day ASC",
            [$days], 'i');
        DB::ok(['daily' => $rows]);
    }
    DB::fail('ประเภทรายงานไม่ถูกต้อง', 400);
}


// ============================================================
// FORGOT / RESET PASSWORD
// ============================================================

function smtpConfigured(): bool {
    return (bool)(envValue('SMTP_HOST') && envValue('SMTP_USER') && envValue('SMTP_PASS'));
}

// ส่งอีเมลข้อความล้วนผ่าน SMTP (SMTP_* ใน .env) — พอร์ต 465 เข้ารหัสตั้งแต่ต่อ พอร์ตอื่นใช้ STARTTLS
function sendMail(string $to, string $subject, string $text): bool {
    if (!smtpConfigured() || preg_match('/[\r\n]/', $to)) return false;
    $host = envValue('SMTP_HOST');
    $port = (int)envValue('SMTP_PORT', 587);
    $user = envValue('SMTP_USER');
    $from = envValue('SMTP_FROM', $user);
    $sock = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 15);
    if (!$sock) { error_log("SMTP connect failed: $errstr"); return false; }
    stream_set_timeout($sock, 15);
    $reply = function (string $code) use ($sock): bool {
        do { $line = fgets($sock, 1024); if ($line === false) return false; } while (($line[3] ?? '') === '-');
        return str_starts_with($line, $code);
    };
    $cmd = function (string $line, string $code) use ($sock, $reply): bool { fwrite($sock, "$line\r\n"); return $reply($code); };
    $mime = fn(string $v): string => '=?UTF-8?B?' . base64_encode($v) . '?=';

    $ok = $reply('220') && $cmd('EHLO kidlearn', '250');
    if ($ok && $port !== 465)
        $ok = $cmd('STARTTLS', '220') && stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) && $cmd('EHLO kidlearn', '250');
    $ok = $ok && $cmd('AUTH LOGIN', '334') && $cmd(base64_encode($user), '334') && $cmd(base64_encode(envValue('SMTP_PASS')), '235')
        && $cmd("MAIL FROM:<$from>", '250') && $cmd("RCPT TO:<$to>", '250') && $cmd('DATA', '354');
    if ($ok) {
        $headers = 'From: ' . $mime(envValue('SMTP_FROM_NAME', 'KidLearn')) . " <$from>\r\n"
            . "To: <$to>\r\nSubject: " . $mime($subject) . "\r\nDate: " . date('r') . "\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
        $ok = $cmd($headers . "\r\n" . chunk_split(base64_encode($text)) . '.', '250');
    }
    fwrite($sock, "QUIT\r\n");
    fclose($sock);
    if (!$ok) error_log("SMTP send to $to failed");
    return $ok;
}

function maskEmail(string $email): string {
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return mb_substr($name, 0, 2) . str_repeat('*', max(1, mb_strlen($name) - 2)) . '@' . $domain;
}

function ensurePasswordResetSchema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!tableColumnExists('password_resets', 'attempts'))
        DB::get()->rawQuery("ALTER TABLE password_resets ADD COLUMN attempts INT NOT NULL DEFAULT 0");
}

// เก็บแค่ hash ของ OTP ผูกกับ user_id (คอลัมน์ token เป็น UNIQUE และ OTP 6 หลักซ้ำข้ามผู้ใช้ได้)
function otpHash(int $userId, string $otp): string {
    return hash('sha256', "$userId:$otp");
}

/** @return 'sent'|'cooldown'|'failed' */
function issuePasswordOtp(array $user, string $purpose): string {
    ensurePasswordResetSchema();
    $db = DB::get();
    $userId = (int)$user['user_id'];
    if ($db->one("SELECT 1 FROM password_resets WHERE user_id=? AND created_at > NOW() - INTERVAL '60 seconds'", [$userId], 'i'))
        return 'cooldown';
    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $db->run("DELETE FROM password_resets WHERE user_id=?", [$userId], 'i');
    $db->run("INSERT INTO password_resets (user_id, token, expires_at) VALUES (?, ?, NOW() + INTERVAL '" . OTP_TTL_MINUTES . " minutes')",
        [$userId, otpHash($userId, $otp)], 'is');
    $sent = sendMail($user['email'], "รหัส OTP สำหรับ$purpose - KidLearn",
        "สวัสดี {$user['full_name']}\n\nรหัส OTP สำหรับ$purpose ของคุณคือ $otp\n"
        . "รหัสนี้ใช้ได้ " . OTP_TTL_MINUTES . " นาที และใช้ได้ครั้งเดียว\n\n"
        . "ถ้าคุณไม่ได้ขอรหัสนี้ ไม่ต้องทำอะไร รหัสผ่านของคุณจะไม่ถูกเปลี่ยน");
    if (!$sent) $db->run("DELETE FROM password_resets WHERE user_id=?", [$userId], 'i');
    return $sent ? 'sent' : 'failed';
}

// ใช้ OTP ได้ครั้งเดียว ผิดครบ OTP_MAX_ATTEMPTS ครั้งต้องขอใหม่ กันการเดาทีละเลข
function consumePasswordOtp(int $userId, string $otp): bool {
    ensurePasswordResetSchema();
    $db = DB::get();
    $row = $db->one("SELECT reset_id, token, attempts FROM password_resets WHERE user_id=? AND used=FALSE AND expires_at > NOW()", [$userId], 'i');
    if (!$row) return false;
    if (!hash_equals($row['token'], otpHash($userId, $otp))) {
        if ((int)$row['attempts'] + 1 >= OTP_MAX_ATTEMPTS)
            $db->run("DELETE FROM password_resets WHERE reset_id=?", [$row['reset_id']], 'i');
        else
            $db->run("UPDATE password_resets SET attempts = attempts + 1 WHERE reset_id=?", [$row['reset_id']], 'i');
        return false;
    }
    $db->run("UPDATE password_resets SET used=TRUE WHERE reset_id=?", [$row['reset_id']], 'i');
    return true;
}

function handleForgotPassword(): never {
    global $body;
    $email = trim($body['email'] ?? '');
    if (!$email) DB::fail('กรุณากรอกอีเมล', 400);
    if (!smtpConfigured()) DB::fail('ระบบยังไม่ได้ตั้งค่าการส่งอีเมล กรุณาติดต่อครูหรือผู้ดูแลระบบ', 503);

    // ตอบข้อความเดียวกันเสมอ ไม่บอกว่าอีเมลนี้มีในระบบหรือไม่
    $user = DB::get()->one("SELECT user_id, email, full_name FROM users WHERE email=? AND is_active=TRUE", [$email], 's');
    if ($user) issuePasswordOtp($user, 'รีเซ็ตรหัสผ่าน');
    DB::ok(['message' => 'หากอีเมลนี้มีในระบบ รหัส OTP จะถูกส่งไปที่อีเมล']);
}

function handleResetPassword(): never {
    global $body;
    $email = trim($body['email']    ?? '');
    $token = trim($body['token']    ?? '');
    $pass  = $body['new_password']  ?? '';

    if (!$email || !$token || !$pass) DB::fail('กรุณากรอกข้อมูลให้ครบ', 400);
    if (strlen($pass) < 6)           DB::fail('รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร', 400);

    $user = DB::get()->one("SELECT user_id FROM users WHERE email=? AND is_active=TRUE", [$email], 's');
    if (!$user || !consumePasswordOtp((int)$user['user_id'], $token))
        DB::fail('รหัส OTP ไม่ถูกต้องหรือหมดอายุแล้ว', 400);

    DB::get()->run("UPDATE users SET password=? WHERE user_id=?",
        [password_hash($pass, PASSWORD_BCRYPT), $user['user_id']], 'si');
    DB::ok(['message' => 'เปลี่ยนรหัสผ่านสำเร็จ']);
}

// ตรวจสอบอีเมลเบื้องต้น (format + ไม่ซ้ำในระบบ)
function handleValidateEmail(): never {
    $email = trim($_GET['email'] ?? '');
    if (!$email) DB::fail('ต้องส่ง email', 400);

    // ตรวจ format
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
        DB::ok(['valid' => false, 'reason' => 'รูปแบบอีเมลไม่ถูกต้อง']);

    // ตรวจซ้ำในระบบ
    $exists = DB::get()->one("SELECT 1 FROM users WHERE email=?", [$email], 's');
    if ($exists)
        DB::ok(['valid' => false, 'reason' => 'อีเมลนี้ถูกใช้งานแล้ว']);

    // ตรวจ domain จาก MX record (basic)
    $domain = substr(strrchr($email, '@'), 1);
    $hasMX  = checkdnsrr($domain, 'MX');
    $hasA   = checkdnsrr($domain, 'A');

    if (!$hasMX && !$hasA)
        DB::ok(['valid' => false, 'reason' => "โดเมน $domain ไม่พบในระบบ DNS"]);

    DB::ok(['valid' => true, 'reason' => 'อีเมลถูกต้อง']);
}


// ============================================================
// โหลดคำถามสำหรับเล่นเกม (public — ไม่ต้อง auth)
// รองรับทุกประเภท: mcq, truefalse, fill, matching, sequence, wordsearch
// ============================================================
// ============================================================
// OFFICER HANDLERS — เจ้าหน้าที่จัดการผู้ใช้
// ============================================================

function handleOfficerUsers(): never {
    authRole('officer', 'admin');
    ensureClassroomSchema();
    $db = DB::get();
    [$dateSql, $dateParams] = accountDateFilter('u.created_at');
    
    // ดึงรายชื่อผู้ใช้ทั้งหมด
    $users = $db->all(
        "SELECT u.user_id, u.username, u.email, u.full_name, u.role, u.is_active, 
                u.created_at, u.updated_at, s.grade, s.classroom_id, c.room_no, s.student_no, p.phone, t.department
         FROM users u
         LEFT JOIN students s ON s.user_id = u.user_id
         LEFT JOIN classrooms c ON c.classroom_id = s.classroom_id
         LEFT JOIN parents p ON p.user_id = u.user_id
         LEFT JOIN teachers t ON t.user_id = u.user_id
         WHERE u.role IN ('student', 'parent', 'teacher', 'officer', 'executive') $dateSql
         ORDER BY u.created_at DESC"
        , $dateParams
    );
    
    DB::ok(['users' => $users]);
}

function handleOfficerUpdateUser(): never {
    global $body;
    authRole('officer', 'admin');
    $db = DB::get();
    
    $uid   = (int)($body['user_id'] ?? 0);
    $name  = trim($body['full_name'] ?? '');
    $email = trim($body['email'] ?? '');
    $phone = trim($body['phone'] ?? '');
    $dept  = trim($body['department'] ?? '');
    
    if (!$uid || !$name) DB::fail('ต้องส่ง user_id และ full_name', 400);
    
    $user = $db->one("SELECT role FROM users WHERE user_id=?", [$uid], 'i');
    if (!$user) DB::fail('ไม่พบผู้ใช้', 404);

    if ($user['role'] === 'parent' && $phone) setParentPhone($uid, $phone);

    // อัปเดต users table
    if ($email) {
        $existing = $db->one("SELECT 1 FROM users WHERE email=? AND user_id!=?", [$email, $uid], 'si');
        if ($existing) DB::fail('อีเมลนี้ถูกใช้แล้ว', 409);
        $db->run("UPDATE users SET full_name=?, email=? WHERE user_id=?", [$name, $email, $uid], 'ssi');
    } else {
        $db->run("UPDATE users SET full_name=? WHERE user_id=?", [$name, $uid], 'si');
    }
    
    // อัปเดต role-specific tables
    if ($user['role'] === 'student' && !empty($body['classroom_id'])) {
        setStudentClassroom($uid, $body['classroom_id']);
    }
    if ($user['role'] === 'student' && array_key_exists('student_no', $body)) {
        $sid = (int)$db->one("SELECT student_id FROM students WHERE user_id=?", [$uid], 'i')['student_id'];
        setStudentNo($sid, $body['student_no']);
    }
    if ($user['role'] === 'teacher' && $dept) {
        $db->run("UPDATE teachers SET department=? WHERE user_id=?", [$dept, $uid], 'si');
    }
    if ($user['role'] === 'officer' && $dept) {
        $db->run("UPDATE officers SET department=? WHERE user_id=?", [$dept, $uid], 'si');
    }
    if ($user['role'] === 'executive' && $dept) {
        $db->run("UPDATE executives SET department=? WHERE user_id=?", [$dept, $uid], 'si');
    }
    
    DB::ok(['message' => 'อัปเดตสำเร็จ']);
}

function handleOfficerDeleteUser(): never {
    global $body;
    authRole('officer', 'admin');
    $db = DB::get();
    
    $uid = (int)($body['user_id'] ?? 0);
    if (!$uid) DB::fail('ต้องส่ง user_id', 400);
    
    $user = $db->one("SELECT role FROM users WHERE user_id=?", [$uid], 'i');
    if (!$user) DB::fail('ไม่พบผู้ใช้', 404);
    if ($user['role'] === 'admin') DB::fail('ไม่สามารถลบผู้ดูแลระบบได้', 403);
    
    // ลบผู้ใช้ (CASCADE จะลบข้อมูลที่เกี่ยวข้อง)
    $db->run("DELETE FROM users WHERE user_id=?", [$uid], 'i');
    
    DB::ok(['message' => 'ลบผู้ใช้สำเร็จ']);
}

// ============================================================
// EXECUTIVE HANDLERS — ผู้บริหาร (View-only)
// ============================================================

function handleExecutiveDashboard(): never {
    authRole('executive', 'admin');
    $db = DB::get();
    [$accountDateSql, $dateParams] = accountDateFilter('u.created_at');
    [$scoreDateSql] = accountDateFilter('sc.played_at');
    $students = $db->one("SELECT COUNT(*) AS c FROM students s JOIN users u ON u.user_id=s.user_id WHERE u.is_active=TRUE$accountDateSql", $dateParams);
    $teachers = $db->one("SELECT COUNT(*) AS c FROM teachers t JOIN users u ON u.user_id=t.user_id WHERE u.is_active=TRUE$accountDateSql", $dateParams);
    $totalPlays = $db->one("SELECT COUNT(*) AS c FROM scores sc WHERE TRUE$scoreDateSql");
    $avgScore = $db->one("SELECT ROUND(AVG(best_score),1) AS a FROM (" . gameScoresSql("TRUE$scoreDateSql") . ") gs");
    
    DB::ok([
        'total_students' => (int)($students['c'] ?? 0),
        'total_teachers' => (int)($teachers['c'] ?? 0),
        'total_plays' => (int)($totalPlays['c'] ?? 0),
        'avg_score' => (float)($avgScore['a'] ?? 0),
    ]);
}

function handleExecutiveUsers(): never {
    authRole('executive', 'admin');
    $db = DB::get();
    [$dateSql, $dateParams] = accountDateFilter('u.created_at');
    // ดึงข้อมูลผู้ใช้ทั้งหมด (View-only)
    $users = $db->all(
        "SELECT u.user_id, u.username, u.full_name, u.email, u.role, u.is_active, u.created_at, u.updated_at,
                s.grade, c.room_no, s.student_no, p.phone, t.department
         FROM users u
         LEFT JOIN students s ON s.user_id = u.user_id
         LEFT JOIN classrooms c ON c.classroom_id = s.classroom_id
         LEFT JOIN parents p ON p.user_id = u.user_id
         LEFT JOIN teachers t ON t.user_id = u.user_id
         WHERE u.is_active = TRUE$dateSql
         ORDER BY u.role, u.full_name"
        , $dateParams
    );
    
    DB::ok(['users' => $users]);
}

function handleExecutiveContent(): never {
    authRole('executive', 'admin');
    $db = DB::get();

    $type = $_GET['type'] ?? 'all';
    
    if ($type === 'scores') {
        [$scoreDateSql] = accountDateFilter('sc.played_at');
        $scores = $db->all(
            "SELECT sc.score_id, sc.score, 100 AS max_score, sc.time_spent, sc.played_at,
                    u.full_name AS student_name,
                    g.name AS game_name,
                    sub.name AS subject_name,
                    sub.icon AS subject_icon
             FROM scores sc
             JOIN students st ON st.student_id = sc.student_id
             JOIN users u ON u.user_id = st.user_id
             LEFT JOIN games g ON g.game_id = sc.game_id
             LEFT JOIN subjects sub ON sub.subject_id = g.subject_id
             WHERE TRUE$scoreDateSql
             ORDER BY sc.played_at DESC
             LIMIT 120"
        );
        DB::ok(['type' => 'scores', 'scores' => $scores]);
    }

    $sql = executiveReportSql($type);
    if ($sql === null) DB::fail('ไม่รู้จักรายงานนี้', 400);
    DB::ok(['type' => $type, 'items' => $db->all($sql)]);
}

// รายงานผู้บริหารตาม DFD 8.0 ช่วงวันที่กรองตามเวลาของแถวนั้น เกม/วิชาไม่มีวันสร้าง จึงกรองที่การเล่นแทน
function executiveReportSql(string $type): ?string {
    [$playDate] = accountDateFilter('sc.played_at');
    $gameScores = gameScoresSql("TRUE$playDate");
    return match ($type) {
        'subjects' => "SELECT sub.subject_id, sub.name, sub.icon,
                (SELECT COUNT(*) FROM lessons l WHERE l.subject_id = sub.subject_id) AS lesson_count,
                (SELECT COUNT(*) FROM games g WHERE g.subject_id = sub.subject_id AND g.is_active) AS game_count,
                COALESCE(SUM(gs.play_count), 0) AS play_count, ROUND(AVG(gs.best_score), 1) AS avg_score
            FROM subjects sub
            LEFT JOIN games g ON g.subject_id = sub.subject_id AND g.is_active
            LEFT JOIN ($gameScores) gs ON gs.game_id = g.game_id
            GROUP BY sub.subject_id ORDER BY sub.order_no, sub.subject_id",
        'lessons' => "SELECT l.lesson_id, l.title, l.grade, l.updated_at, sub.name AS subject_name,
                u.full_name AS creator_name, g.name AS game_name,
                (SELECT COUNT(*) FROM lesson_classrooms lc WHERE lc.lesson_id = l.lesson_id) AS room_count
            FROM lessons l JOIN subjects sub ON sub.subject_id = l.subject_id
            LEFT JOIN users u ON u.user_id = l.created_by
            LEFT JOIN games g ON g.game_id = l.game_id
            WHERE TRUE" . accountDateFilter('l.updated_at')[0] . "
            ORDER BY l.updated_at DESC",
        'games' => "SELECT g.game_id, g.name, g.game_type, g.grade, g.status, sub.name AS subject_name,
                u.full_name AS creator_name,
                (SELECT COUNT(*) FROM questions q WHERE q.game_id = g.game_id) AS question_count,
                COUNT(gs.student_id) AS student_count, COALESCE(SUM(gs.play_count), 0) AS play_count,
                ROUND(AVG(gs.best_score), 1) AS avg_score
            FROM games g JOIN subjects sub ON sub.subject_id = g.subject_id
            LEFT JOIN users u ON u.user_id = g.created_by
            LEFT JOIN ($gameScores) gs ON gs.game_id = g.game_id
            WHERE g.is_active
            GROUP BY g.game_id, sub.name, u.full_name ORDER BY play_count DESC, g.game_id DESC",
        'assessments' => "SELECT m.mastery_id, u.full_name AS student_name, st.grade, c.room_no, sub.name AS subject_name,
                m.skill_name, m.mastery_score, m.attempts_count, m.updated_at
            FROM student_mastery m
            JOIN students st ON st.student_id = m.student_id
            JOIN users u ON u.user_id = st.user_id
            LEFT JOIN classrooms c ON c.classroom_id = st.classroom_id
            LEFT JOIN subjects sub ON sub.subject_id = m.subject_id
            WHERE TRUE" . accountDateFilter('m.updated_at')[0] . "
            ORDER BY m.mastery_score, m.updated_at DESC LIMIT 300",
        'recommendations' => "SELECT r.rec_id, u.full_name AS student_name, st.grade, c.room_no, sub.name AS subject_name,
                r.rec_type, r.message, r.created_at
            FROM recommendations r
            JOIN students st ON st.student_id = r.student_id
            JOIN users u ON u.user_id = st.user_id
            LEFT JOIN classrooms c ON c.classroom_id = st.classroom_id
            LEFT JOIN subjects sub ON sub.subject_id = r.subject_id
            WHERE TRUE" . accountDateFilter('r.created_at')[0] . "
            ORDER BY r.created_at DESC LIMIT 300",
        default => null,
    };
}


// ============================================================
// สร้างเจ้าหน้าที่/ผู้บริหาร — Admin เรียกได้
// ============================================================
function handleAdminCreateStaff(): never {
    global $body;
    authRole('admin');
    _doCreateStaff($body);
}

// ============================================================
// สร้างเจ้าหน้าที่/ผู้บริหาร — Officer เรียกได้
// ============================================================
function handleOfficerCreateStaff(): never {
    global $body;
    authRole('officer', 'admin');
    _doCreateStaff($body);
}

// ── รหัสประจำตัวครู (ใช้สมัครบัญชีครูได้รหัสละครั้ง) ──────────────────
function ensureTeacherCodeSchema(): void {
    if (tableColumnExists('teacher_codes', 'code')) return;
    DB::get()->rawQuery(file_get_contents(__DIR__ . '/kidlearn_patch_teacher_codes.sql'));
}

function handleTeacherCodes(): never {
    authRole('officer', 'admin');
    ensureTeacherCodeSchema();
    DB::ok(['codes' => DB::get()->all(
        "SELECT c.code, c.note, c.created_at, c.used_at,
                t.user_id AS teacher_id, t.full_name AS teacher_name, t.username AS teacher_username,
                m.full_name AS created_by_name
         FROM teacher_codes c
         LEFT JOIN users t ON t.user_id = c.used_by
         LEFT JOIN users m ON m.user_id = c.created_by
         ORDER BY c.created_at DESC")]);
}

function handleCreateTeacherCode(): never {
    global $body;
    authRole('officer', 'admin');
    ensureTeacherCodeSchema();
    $db   = DB::get();
    $note = mb_substr(trim((string)($body['note'] ?? '')), 0, 255);
    $code = trim((string)($body['code'] ?? ''));
    if ($code === '') {
        // สุ่มเลข 8 หลัก ชนกับรหัสเดิมได้ยาก ถ้าชนก็สุ่มใหม่
        do $code = str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        while ($db->one("SELECT 1 FROM teacher_codes WHERE code=?", [$code]));
    } elseif (mb_strlen($code) < 6 || mb_strlen($code) > 100) {
        // หน้าสมัครไม่จำกัดจำนวนครั้ง รหัสสั้นเกินไปจะถูกเดาได้
        DB::fail('รหัสประจำตัวครูต้องยาว 6-100 ตัวอักษร', 400);
    } elseif ($db->one("SELECT 1 FROM teacher_codes WHERE code=?", [$code])) {
        DB::fail('มีรหัสนี้อยู่แล้ว', 409);
    }
    $db->run("INSERT INTO teacher_codes (code, note, created_by) VALUES (?,?,?)", [$code, $note, myId()]);
    DB::ok(['code' => $code]);
}

function handleDeleteTeacherCode(): never {
    global $body;
    authRole('officer', 'admin');
    ensureTeacherCodeSchema();
    // ลบได้เฉพาะรหัสที่ยังไม่มีครูใช้ เพื่อเก็บประวัติว่าครูคนไหนสมัครด้วยรหัสอะไร
    $row = DB::get()->one("DELETE FROM teacher_codes WHERE code=? AND used_at IS NULL RETURNING code",
        [trim((string)($body['code'] ?? ''))]);
    if (!$row) DB::fail('ลบไม่ได้ รหัสนี้ไม่มีอยู่หรือมีครูใช้แล้ว', 409);
    DB::ok();
}

// ── ฟังก์ชันกลางสร้าง officer / executive ──────────────────
function _doCreateStaff(array $body): never {
    $db         = DB::get();
    $role       = $body['role']       ?? '';
    $username   = trim($body['username']   ?? '');
    $email      = trim($body['email']      ?? '');
    $password   = $body['password']   ?? '';
    $full_name  = trim($body['full_name']  ?? '');
    $department = trim($body['department'] ?? '');
    $title      = trim($body['title']      ?? '');      // executive เท่านั้น
    $permissions= trim($body['permissions']?? '');

    // validation
    if (!in_array($role, ['officer', 'executive'], true))
        DB::fail('role ต้องเป็น officer หรือ executive', 400);
    if (!$username || !$email || !$full_name)
        DB::fail('ต้องกรอก username, email, ชื่อ-นามสกุล', 400);

    // ตรวจ username / email ซ้ำ
    if ($db->one("SELECT user_id FROM users WHERE username=?", [$username], 's'))
        DB::fail("username '$username' มีอยู่แล้ว", 409);
    if ($db->one("SELECT user_id FROM users WHERE email=?", [$email], 's'))
        DB::fail("email '$email' มีอยู่แล้ว", 409);

    if (strlen($password) < 8)
        DB::fail('Password must be at least 8 characters', 400);

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $db->run(
        "INSERT INTO users (username,email,password,role,full_name) VALUES (?,?,?,?,?)",
        [$username, $email, $hash, $role, $full_name], 'sssss'
    );
    $uid = $db->insertId();

    if ($role === 'officer') {
        $db->run(
            "INSERT INTO officers (user_id,department,permissions) VALUES (?,?,?)",
            [$uid, $department ?: null, $permissions ?: null], 'iss'
        );
    } else {
        $db->run(
            "INSERT INTO executives (user_id,title,department,permissions) VALUES (?,?,?,?)",
            [$uid, $title ?: null, $department ?: null, $permissions ?: null], 'isss'
        );
    }

    DB::ok(['user_id' => $uid, 'message' => "สร้าง $role สำเร็จ"]);
}

function handleStudentPlansV2(): never {
    authRole('student', 'parent', 'teacher', 'admin');
    $db = DB::get();
    $requestedStudentId = (int)($_GET['student_id'] ?? 0);
    $role = myRole();

    if (in_array($role, ['teacher', 'admin'], true)) {
        if ($requestedStudentId > 0 && !teacherCanSeeStudent($requestedStudentId)) DB::fail('ไม่มีสิทธิ์ดูนักเรียนคนนี้', 403);
        if ($requestedStudentId > 0) {
            $plans = $db->all(
                "SELECT lp.plan_id, lp.student_id, u.full_name AS student_name, lp.title, lp.description, lp.week_start, lp.due_at, lp.status,
                        lpi.item_id, lpi.game_id, lpi.lesson_no, lpi.target_score, lpi.sort_order,
                        g.name AS game_name, g.icon AS game_icon, sub.name AS subject_name,
                        COALESCE(best.best_score, 0) AS best_score
                 FROM learning_plans lp
                 JOIN students st ON st.student_id = lp.student_id
                 JOIN users u ON u.user_id = st.user_id
                 LEFT JOIN learning_plan_items lpi ON lpi.plan_id = lp.plan_id
                 LEFT JOIN games g ON g.game_id = lpi.game_id
                 LEFT JOIN subjects sub ON sub.subject_id = g.subject_id
                 LEFT JOIN (" . gameScoresSql('sc.student_id=?') . ") best ON best.student_id = lp.student_id AND best.game_id = lpi.game_id
                 WHERE lp.student_id=?
                 ORDER BY lp.week_start DESC, lp.plan_id DESC, lpi.sort_order ASC",
                [$requestedStudentId, $requestedStudentId], 'ii'
            );
        } else {
            $plans = $db->all(
                "SELECT lp.plan_id, lp.student_id, u.full_name AS student_name, lp.title, lp.description, lp.week_start, lp.due_at, lp.status,
                        lpi.item_id, lpi.game_id, lpi.lesson_no, lpi.target_score, lpi.sort_order,
                        g.name AS game_name, g.icon AS game_icon, sub.name AS subject_name,
                        COALESCE(best.best_score, 0) AS best_score
                 FROM learning_plans lp
                 JOIN students st ON st.student_id = lp.student_id
                 JOIN users u ON u.user_id = st.user_id
                 LEFT JOIN learning_plan_items lpi ON lpi.plan_id = lp.plan_id
                 LEFT JOIN games g ON g.game_id = lpi.game_id
                 LEFT JOIN subjects sub ON sub.subject_id = g.subject_id
                 LEFT JOIN (" . gameScoresSql() . ") best ON best.student_id = lp.student_id AND best.game_id = lpi.game_id
                 WHERE " . teacherScopeSql('st.classroom_id') . "
                 ORDER BY lp.week_start DESC, lp.plan_id DESC, lpi.sort_order ASC"
            );
        }

        DB::ok(['plans' => $plans]);
    }

    $studentId = resolveStudentScope($requestedStudentId);
    if (!$studentId) DB::fail('ไม่พบ student_id', 404);

    $plans = $db->all(
        "SELECT lp.plan_id, lp.student_id, u.full_name AS student_name, lp.title, lp.description, lp.week_start, lp.due_at, lp.status,
                lpi.item_id, lpi.game_id, lpi.lesson_no, lpi.target_score, lpi.sort_order,
                g.name AS game_name, g.icon AS game_icon, sub.name AS subject_name,
                COALESCE(best.best_score, 0) AS best_score
         FROM learning_plans lp
         JOIN students st ON st.student_id = lp.student_id
         JOIN users u ON u.user_id = st.user_id
         LEFT JOIN learning_plan_items lpi ON lpi.plan_id = lp.plan_id
         LEFT JOIN games g ON g.game_id = lpi.game_id
         LEFT JOIN subjects sub ON sub.subject_id = g.subject_id
         LEFT JOIN (" . gameScoresSql('sc.student_id=?') . ") best ON best.student_id = lp.student_id AND best.game_id = lpi.game_id
         WHERE lp.student_id=?
         ORDER BY lp.week_start DESC, lp.plan_id DESC, lpi.sort_order ASC",
        [$studentId, $studentId], 'ii'
    );
    DB::ok(['plans' => $plans]);
}

function handleCreatePlanV3(): never {
    global $body;
    authRole('teacher', 'admin');
    $db = DB::get();

    $title = trim((string)($body['title'] ?? 'แผนรายสัปดาห์'));
    $description = trim((string)($body['description'] ?? ''));
    $weekStart = trim((string)($body['week_start'] ?? date('Y-m-d')));
    $dueAt = trim((string)($body['due_at'] ?? ''));
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];

    $studentIds = [];
    $singleStudentId = (int)($body['student_id'] ?? 0);
    if ($singleStudentId > 0) $studentIds[] = $singleStudentId;
    if (is_array($body['student_ids'] ?? null)) {
        foreach ($body['student_ids'] as $candidateId) {
            $candidateId = (int)$candidateId;
            if ($candidateId > 0) $studentIds[] = $candidateId;
        }
    }
    $studentIds = array_values(array_unique($studentIds));

    if (!$studentIds || !$items) DB::fail('ต้องมี student_id หรือ student_ids และรายการเกม', 400);

    $createdPlans = [];
    foreach ($studentIds as $studentId) {
        $student = $db->one(
            "SELECT st.student_id, u.full_name
             FROM students st
             JOIN users u ON u.user_id = st.user_id
             WHERE st.student_id=?",
            [$studentId], 'i'
        );
        if (!$student || !teacherCanSeeStudent($studentId)) continue;

        $db->run(
            "INSERT INTO learning_plans (student_id, teacher_user_id, title, description, week_start, due_at, status)
             VALUES (?,?,?,?,?,?, 'active')",
            [$studentId, myId(), $title, $description, $weekStart, $dueAt ?: null],
            'iissss'
        );
        $planId = $db->insertId();

        $sortOrder = 1;
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['game_id'])) continue;
            $db->run(
                "INSERT INTO learning_plan_items (plan_id, game_id, lesson_no, target_score, sort_order)
                 VALUES (?,?,?,?,?)",
                [$planId, (int)$item['game_id'], (int)($item['lesson_no'] ?? 1), (int)($item['target_score'] ?? 80), $sortOrder++],
                'iiiii'
            );
        }

        createParentNotificationUnique(
            $studentId,
            'มีแผนการเรียนใหม่',
            'ครูได้มอบหมายแผน "' . $title . '" ให้กับ ' . $student['full_name'],
            'info',
            '??',
            'plan_' . $planId
        );
        logAudit('plan_created', 'learning_plan', (string)$planId, $title, ['student_id' => $studentId, 'item_count' => count($items)]);
        try { refreshStudentNotifications($studentId); } catch (Exception $e) {}

        $createdPlans[] = [
            'plan_id' => $planId,
            'student_id' => $studentId,
            'student_name' => $student['full_name'],
        ];
    }

    if (!$createdPlans) DB::fail('ไม่พบนักเรียนที่เลือก', 404);

    DB::ok([
        'plan_id' => $createdPlans[0]['plan_id'],
        'plan_ids' => array_column($createdPlans, 'plan_id'),
        'created' => $createdPlans,
        'created_count' => count($createdPlans),
    ]);
}
