<?php
/** Isolated regression test: employee profiles must work independently of login roles. */
declare(strict_types=1);
define('DOWE_BOOT', true);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec(<<<'SQL'
CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, status TEXT);
CREATE TABLE roles (id INTEGER PRIMARY KEY, slug TEXT);
CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER);
CREATE TABLE employees (user_id INTEGER PRIMARY KEY, job_title TEXT, availability_status TEXT);
CREATE TABLE employee_availability (user_id INTEGER, day_of_week INTEGER, start_time TEXT, end_time TEXT, is_available INTEGER);
CREATE TABLE business_hours (day_of_week INTEGER, is_closed INTEGER, open_time TEXT, close_time TEXT);
CREATE TABLE holiday_hours (holiday_date TEXT, is_closed INTEGER);
CREATE TABLE service_requests (id INTEGER PRIMARY KEY, assigned_user_id INTEGER, status TEXT, tracking_number TEXT, customer_name TEXT, service_label TEXT, priority TEXT, updated_at TEXT);
CREATE TABLE service_assignments (request_id INTEGER, user_id INTEGER, assigned_by INTEGER, action TEXT, created_at TEXT);
CREATE TABLE service_request_history (request_id INTEGER, status TEXT, note TEXT, user_id INTEGER, created_at TEXT);
CREATE TABLE appointments (id INTEGER PRIMARY KEY, request_id INTEGER, customer_id INTEGER, user_id INTEGER, title TEXT, start_at TEXT, end_at TEXT, status TEXT, notes TEXT, contact_name TEXT, contact_email TEXT, contact_phone TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT);
CREATE TABLE appointment_history (appointment_id INTEGER, action TEXT, detail TEXT, user_id INTEGER, created_at TEXT);
INSERT INTO users VALUES (1,'Owner','active'),(2,'Suspended employee','suspended'),(3,'Customer','active'),(4,'Legacy employee','active'),(5,'Administrator without profile','active'),(6,'Dispatcher','active');
INSERT INTO roles VALUES (1,'super_admin'),(2,'employee'),(3,'customer'),(4,'administrator'),(5,'dispatcher');
INSERT INTO user_roles VALUES (1,1),(1,2),(2,2),(3,3),(4,2),(5,4),(6,5);
INSERT INTO employees VALUES (1,'Owner','available'),(2,'Technician','available'),(6,'Dispatcher','available');
INSERT INTO service_requests VALUES (1,NULL,'assigned','TEST','Synthetic customer','Synthetic service','scheduled',NULL);
SQL);
function db_stmt(string $sql,array $params=[]): PDOStatement { global $pdo; $q=$pdo->prepare($sql); $q->execute($params); return $q; }
function db_all(string $sql,array $params=[]): array { return db_stmt($sql,$params)->fetchAll(); }
function db_one(string $sql,array $params=[]): ?array { return db_stmt($sql,$params)->fetch() ?: null; }
function db_val(string $sql,array $params=[]): mixed { return db_stmt($sql,$params)->fetchColumn(); }
function db_exec(string $sql,array $params=[]): int { return db_stmt($sql,$params)->rowCount(); }
function db_insert(string $sql,array $params=[]): int { global $pdo; db_exec($sql,$params); return (int)$pdo->lastInsertId(); }
function now_utc(): string { return gmdate('Y-m-d H:i:s'); }
function app_tz(): DateTimeZone { return new DateTimeZone('America/Denver'); }
function local_to_utc(string $s): ?string { return (new DateTimeImmutable($s,app_tz()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
function fmt_dt(string $s): string { return $s; }
function notify_user(mixed ...$args): void {}
function notify_permission(mixed ...$args): void {}
function audit(mixed ...$args): void {}
require dirname(__DIR__,2).'/assets/extras/service-requests.php';
require dirname(__DIR__,2).'/assets/extras/scheduling.php';
function check(string $label,bool $ok): void { if (!$ok) { throw new RuntimeException('FAIL '.$label); } echo 'PASS '.$label.PHP_EOL; }
// Remove the employee role first: owner has only the administrator role in production.
db_exec('DELETE FROM user_roles WHERE user_id=1 AND role_id=2');
check('owner appears with only super_admin role', employee_for_assignment(1)['job_title'] === 'Owner');
check('dispatcher employee profile is included', employee_for_assignment(6) !== null);
check('suspended account excluded', employee_for_assignment(2) === null);
check('customer and non-employee administrator excluded', employee_for_assignment(3) === null && employee_for_assignment(5) === null);
check('legacy employee-role account retained', employee_for_assignment(4) !== null);
db_exec('INSERT INTO user_roles VALUES (1,2)');
check('multiple roles do not duplicate employee', count(array_filter(employees_list(),static fn($r) => (int)$r['id'] === 1)) === 1);
db_exec('DELETE FROM user_roles WHERE user_id=1 AND role_id=2');
check('dispatch accepts owner assignment', request_assign(1,1,1) && (int)db_val('SELECT assigned_user_id FROM service_requests WHERE id=1') === 1);
check('dispatch refuses suspended employee', !request_assign(1,2,1) && (int)db_val('SELECT assigned_user_id FROM service_requests WHERE id=1') === 1);
$day = new DateTimeImmutable('tomorrow',app_tz()); $date=$day->format('Y-m-d'); $dow=(int)$day->format('w');
db_exec('INSERT INTO business_hours VALUES (?,0,?,?)',[$dow,'09:00','17:00']);
db_exec('INSERT INTO employee_availability VALUES (1,?,?,?,1)',[$dow,'10:00','12:00']);
$slots=schedule_slots($date);
check('any-technician availability includes owners actual hours',array_column($slots['slots'],'start') === [$date.' 10:00',$date.' 11:00']);
check('specific owner slots available',schedule_slots($date,1)['slots'] === $slots['slots']);
check('suspended employee slots refused',!schedule_slots($date,2)['ok']);
$booking=appointment_create(['start_local'=>$date.' 10:00','title'=>'Synthetic owner appointment','user_id'=>1],1);
check('appointment can be assigned to owner',$booking['ok'] && (int)db_val('SELECT user_id FROM appointments WHERE id=?',[$booking['id']]) === 1);
check('owner double booking refused',!appointment_create(['start_local'=>$date.' 10:00','title'=>'Overlap','user_id'=>1],1)['ok']);
check('owner booking blocks same time in any-technician slots',array_column(schedule_slots($date)['slots'],'start') === [$date.' 11:00']);
check('appointment refuses non-staff user',!appointment_create(['start_local'=>$date.' 11:00','title'=>'Invalid','user_id'=>3],1)['ok']);
check('owner administrator role remains intact',(int)db_val('SELECT COUNT(*) FROM user_roles WHERE user_id=1 AND role_id=1')===1);
