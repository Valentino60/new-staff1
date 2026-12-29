<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

try {
    $requiredSecret = getenv('APP_SECRET') ?: '';
    if (strlen($requiredSecret) < 32) {
        json_response(['error' => 'Server is not configured. Set APP_SECRET to at least 32 characters.'], 503);
    }

    start_session();
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path = trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
    $segments = array_values(array_filter(explode('/', preg_replace('#^api/?#', '', $path) ?? ''), 'strlen'));
    $body = in_array($method, ['POST','PUT','PATCH'], true) ? request_data() : [];

    if ($method === 'GET' && $segments === ['health']) {
        $tableExists = db()->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn();
        json_response(['ok' => (bool) $tableExists, 'database' => $tableExists ? 'ready' : 'setup_required']);
    }
    if ($method === 'GET' && $segments === ['csrf']) {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        json_response(['csrf' => $_SESSION['csrf']]);
    }

    $isWebhook = $segments === ['payments','mpesa','callback'] && $method === 'POST';
    if (!$isWebhook && in_array($method, ['POST','PUT','PATCH','DELETE'], true)) {
        require_csrf();
    }

    if ($method === 'GET' && $segments === ['me']) {
        $user = current_user();
        json_response(['user' => $user]);
    }
    if ($method === 'POST' && $segments === ['register']) {
        $registrationKey = hash_hmac('sha256', 'register|' . ($_SERVER['REMOTE_ADDR'] ?? ''), $requiredSecret);
        $registrationRate = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE identity_hash=? AND attempted_at>?');
        $registrationRate->execute([$registrationKey, time() - 3600]);
        if ((int) $registrationRate->fetchColumn() >= 10) {
            json_response(['error' => 'Registration limit reached. Try again later.'], 429);
        }
        db()->prepare('INSERT INTO login_attempts(identity_hash,attempted_at) VALUES(?,?)')->execute([$registrationKey,time()]);
        $email = valid_email($body['email'] ?? null);
        $name = clean_text($body['full_name'] ?? null, 120, 'Name');
        $password = clean_text($body['password'] ?? null, 200, 'Password');
        if (strlen($password) < 12) {
            json_response(['error' => 'Password must be at least 12 characters.'], 422);
        }
        $phone = clean_text($body['phone'] ?? '', 32, 'Phone', false);
        $organization = clean_text($body['organization'] ?? '', 160, 'Organization', false);
        $pdo = db();
        $roleId = (int) $pdo->query("SELECT id FROM roles WHERE name='customer'")->fetchColumn();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('INSERT INTO users(role_id,email,password_hash,full_name,phone) VALUES(?,?,?,?,?)');
            $statement->execute([$roleId, $email, password_hash($password, PASSWORD_DEFAULT), $name, $phone]);
            $userId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO customers(user_id,organization) VALUES(?,?)')->execute([$userId, $organization]);
            $pdo->commit();
        } catch (PDOException $error) {
            $pdo->rollBack();
            if (str_contains($error->getMessage(), 'UNIQUE')) {
                json_response(['error' => 'An account with that email already exists.'], 409);
            }
            throw $error;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['user' => current_user(), 'csrf' => $_SESSION['csrf']], 201);
    }
    if ($method === 'POST' && $segments === ['login']) {
        $email = valid_email($body['email'] ?? null);
        $password = clean_text($body['password'] ?? null, 200, 'Password');
        $identity = hash_hmac('sha256', strtolower($email) . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''), $requiredSecret);
        $pdo = db();
        $limit = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE identity_hash=? AND attempted_at > ?');
        $limit->execute([$identity, time() - 900]);
        if ((int) $limit->fetchColumn() >= 5) {
            json_response(['error' => 'Too many sign-in attempts. Try again in 15 minutes.'], 429);
        }
        $statement = $pdo->prepare('SELECT u.id,u.password_hash,u.active FROM users u WHERE u.email=?');
        $statement->execute([$email]);
        $record = $statement->fetch();
        if (!$record || (int) $record['active'] !== 1 || !password_verify($password, $record['password_hash'])) {
            $pdo->prepare('INSERT INTO login_attempts(identity_hash,attempted_at) VALUES(?,?)')->execute([$identity, time()]);
            json_response(['error' => 'Email or password is incorrect.'], 401);
        }
        $pdo->prepare('DELETE FROM login_attempts WHERE identity_hash=?')->execute([$identity]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $record['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['user' => current_user(), 'csrf' => $_SESSION['csrf']]);
    }
    if ($method === 'POST' && $segments === ['logout']) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000,'path' => $cookie['path'],'secure' => $cookie['secure'],'httponly' => true,'samesite' => 'Strict']);
        }
        session_destroy();
        json_response(['ok' => true]);
    }
    if ($method === 'POST' && $segments === ['password','forgot']) {
        $email = valid_email($body['email'] ?? null);
        $resetKey = hash_hmac('sha256', 'reset|' . $email . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''), $requiredSecret);
        $resetRate = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE identity_hash=? AND attempted_at>?');
        $resetRate->execute([$resetKey, time() - 3600]);
        if ((int) $resetRate->fetchColumn() >= 3) {
            json_response(['message' => 'If the account exists, password reset instructions will be provided.']);
        }
        db()->prepare('INSERT INTO login_attempts(identity_hash,attempted_at) VALUES(?,?)')->execute([$resetKey,time()]);
        $statement = db()->prepare('SELECT id FROM users WHERE email=? AND active=1');
        $statement->execute([$email]);
        $userId = $statement->fetchColumn();
        $response = ['message' => 'If the account exists, password reset instructions will be provided.'];
        if ($userId) {
            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            db()->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at) VALUES(?,?,?)')
                ->execute([(int) $userId, $tokenHash, time() + 1800]);
            $url = rtrim(getenv('APP_URL') ?: '', '/') . '/portal.html?token=' . rawurlencode($rawToken);
            if (getenv('MAIL_FROM')) {
                if (!send_email($email, 'Iceberry password reset', "Reset your password within 30 minutes:\n$url")) {
                    error_log('Password reset email could not be sent.');
                }
            } elseif ((getenv('APP_ENV') ?: 'development') === 'development') {
                $response['development_reset_url'] = $url;
            }
        }
        json_response($response);
    }
    if ($method === 'POST' && $segments === ['password','reset']) {
        $token = clean_text($body['token'] ?? null, 128, 'Reset token');
        $password = clean_text($body['password'] ?? null, 200, 'Password');
        if (strlen($password) < 12) {
            json_response(['error' => 'Password must be at least 12 characters.'], 422);
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('SELECT id,user_id FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>?');
            $statement->execute([hash('sha256', $token), time()]);
            $reset = $statement->fetch();
            if (!$reset) {
                $pdo->rollBack();
                json_response(['error' => 'Reset link is invalid or expired.'], 400);
            }
            $pdo->prepare('UPDATE users SET password_hash=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $reset['user_id']]);
            $pdo->prepare('UPDATE password_reset_tokens SET used_at=? WHERE id=?')->execute([time(), (int) $reset['id']]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        json_response(['ok' => true, 'message' => 'Password updated. You can now sign in.']);
    }

    if ($method === 'POST' && $segments === ['contact']) {
        $name = clean_text($body['full_name'] ?? null, 120, 'Name');
        $email = valid_email($body['email'] ?? null);
        $phone = clean_text($body['phone'] ?? '', 32, 'Phone', false);
        $subject = clean_text($body['subject'] ?? null, 160, 'Subject');
        $message = clean_text($body['message'] ?? null, 5000, 'Message');
        $secret = $requiredSecret;
        $identity = hash_hmac('sha256', 'contact|' . ($_SERVER['REMOTE_ADDR'] ?? ''), $secret);
        $rate = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE identity_hash=? AND attempted_at>?');
        $rate->execute([$identity, time() - 3600]);
        if ((int) $rate->fetchColumn() >= 8) {
            json_response(['error' => 'Message limit reached. Please try again later.'], 429);
        }
        db()->prepare('INSERT INTO login_attempts(identity_hash,attempted_at) VALUES(?,?)')->execute([$identity, time()]);
        $statement = db()->prepare('INSERT INTO contact_messages(full_name,email,phone,subject,message) VALUES(?,?,?,?,?)');
        $statement->execute([$name, $email, $phone, $subject, $message]);
        $messageId = (int) db()->lastInsertId();
        $admins = db()->query("SELECT id,email FROM users WHERE role_id=(SELECT id FROM roles WHERE name='admin') AND active=1")->fetchAll();
        foreach ($admins as $admin) {
            notify((int) $admin['id'], 'New contact message', "From $name: $subject");
            if (getenv('MAIL_FROM')) {
                $mailSubject = str_replace(["\r", "\n"], ' ', $subject);
                if (!send_email($admin['email'], "Iceberry contact: $mailSubject", "From: $name <$email>\nPhone: $phone\n\n$message", $email)) {
                    error_log('Contact notification email could not be sent.');
                }
            }
        }
        json_response(['ok' => true, 'id' => $messageId, 'message' => 'Your message has been received.'], 201);
    }

    if ($method === 'GET' && $segments === ['services']) {
        json_response(['items' => db()->query('SELECT id,slug,title,description,category FROM services WHERE active=1 ORDER BY id')->fetchAll()]);
    }
    if ($method === 'GET' && $segments === ['projects']) {
        json_response(['items' => db()->query("SELECT id,title,description,category,technologies,status,is_demo FROM projects WHERE is_demo=1 OR status='completed' ORDER BY created_at DESC LIMIT 100")->fetchAll()]);
    }
    if ($method === 'GET' && $segments === ['blog']) {
        json_response(['items' => db()->query("SELECT id,title,slug,excerpt,body,published_at FROM blog_posts WHERE published=1 ORDER BY published_at DESC LIMIT 50")->fetchAll()]);
    }
    if ($method === 'GET' && $segments === ['jobs']) {
        json_response(['items' => db()->query('SELECT id,title,location,employment_type,description,requirements FROM job_vacancies WHERE active=1 ORDER BY created_at DESC')->fetchAll()]);
    }
    if ($method === 'GET' && $segments === ['team']) {
        json_response(['items'=>db()->query("SELECT e.id,e.title,e.bio,u.full_name,e.photo_upload_id FROM employees e LEFT JOIN users u ON u.id=e.user_id WHERE e.active=1 ORDER BY e.id")->fetchAll()]);
    }
    if ($method === 'GET' && count($segments) === 3 && $segments[0] === 'team' && ctype_digit($segments[1]) && $segments[2] === 'photo') {
        $statement=db()->prepare('SELECT u.stored_name,u.mime_type FROM employees e JOIN uploads u ON u.id=e.photo_upload_id WHERE e.id=? AND e.active=1 AND u.mime_type IN ("image/jpeg","image/png","image/webp")');
        $statement->execute([(int)$segments[1]]);
        $photo=$statement->fetch();
        if(!$photo)json_response(['error'=>'Profile image not found.'],404);
        $photoPath=uploads_dir().'/'.$photo['stored_name'];
        if(!is_file($photoPath))json_response(['error'=>'Profile image is missing.'],404);
        header('Content-Type: '.$photo['mime_type']);
        header('Cache-Control: public, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        readfile($photoPath);
        exit;
    }
    if ($method === 'POST' && $segments === ['applications']) {
        $name = clean_text($body['full_name'] ?? null, 120, 'Name');
        $email = valid_email($body['email'] ?? null);
        $phone = clean_text($body['phone'] ?? '', 32, 'Phone', false);
        $letter = clean_text($body['cover_letter'] ?? '', 5000, 'Cover letter', false);
        $vacancyId = isset($body['vacancy_id']) && $body['vacancy_id'] !== '' ? (int) $body['vacancy_id'] : null;
        if ($vacancyId) {
            $job = db()->prepare('SELECT id FROM job_vacancies WHERE id=? AND active=1');
            $job->execute([$vacancyId]);
            if (!$job->fetchColumn()) json_response(['error' => 'That vacancy is no longer available.'], 422);
        }
        if (!isset($_FILES['cv']) || $_FILES['cv']['error'] !== UPLOAD_ERR_OK) json_response(['error'=>'Attach your CV as a PDF, DOC, or DOCX file.'],422);
        $uploadId = store_upload(null, $_FILES['cv'], true);
        $statement = db()->prepare('INSERT INTO job_applications(vacancy_id,full_name,email,phone,cover_letter,cv_upload_id) VALUES(?,?,?,?,?,?)');
        $statement->execute([$vacancyId, $name, $email, $phone, $letter, $uploadId]);
        $applicationId = (int) db()->lastInsertId();
        foreach (db()->query("SELECT id FROM users WHERE role_id=(SELECT id FROM roles WHERE name='admin') AND active=1")->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
            notify((int) $adminId, 'New job application', "Application from $name.");
        }
        json_response(['ok' => true, 'id' => $applicationId, 'message' => 'Your application has been received.'], 201);
    }
    if ($method === 'GET' && $segments === ['settings']) {
        $settings = db()->query("SELECT key,value FROM website_settings WHERE key IN ('company_name','company_email','whatsapp_number','currency','business_hours')")->fetchAll();
        json_response(['settings' => array_column($settings, 'value', 'key')]);
    }

    if ($method === 'GET' && $segments === ['notifications']) {
        $user = require_user();
        $statement = db()->prepare('SELECT id,title,message,read_at,created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100');
        $statement->execute([(int) $user['id']]);
        json_response(['items' => $statement->fetchAll()]);
    }
    if (count($segments) === 2 && $segments[0] === 'notifications' && ctype_digit($segments[1]) && $method === 'PATCH') {
        $user = require_user();
        $statement = db()->prepare('UPDATE notifications SET read_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?');
        $statement->execute([(int) $segments[1], (int) $user['id']]);
        json_response(['ok' => $statement->rowCount() > 0]);
    }
    if ($method === 'PATCH' && $segments === ['profile']) {
        $user = require_user();
        $name = clean_text($body['full_name'] ?? $user['full_name'], 120, 'Name');
        $phone = clean_text($body['phone'] ?? $user['phone'], 32, 'Phone', false);
        db()->prepare('UPDATE users SET full_name=?,phone=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$name,$phone,(int) $user['id']]);
        json_response(['user' => current_user()]);
    }
    if ($method === 'POST' && $segments === ['password','change']) {
        $user = require_user();
        $old = clean_text($body['current_password'] ?? null, 200, 'Current password');
        $new = clean_text($body['new_password'] ?? null, 200, 'New password');
        if (strlen($new) < 12) json_response(['error' => 'New password must be at least 12 characters.'], 422);
        $statement = db()->prepare('SELECT password_hash FROM users WHERE id=?');
        $statement->execute([(int) $user['id']]);
        if (!password_verify($old, (string) $statement->fetchColumn())) json_response(['error' => 'Current password is incorrect.'], 422);
        db()->prepare('UPDATE users SET password_hash=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT),(int) $user['id']]);
        session_regenerate_id(true);
        json_response(['ok' => true]);
    }

    if ($method === 'POST' && $segments === ['uploads']) {
        $user = require_user();
        if (!isset($_FILES['file'])) json_response(['error' => 'Choose a file to upload.'], 422);
        $uploadId = store_upload((int) $user['id'], $_FILES['file'], false);
        json_response(['id' => $uploadId], 201);
    }
    if (count($segments) === 3 && $segments[0] === 'projects' && ctype_digit($segments[1]) && $segments[2] === 'files' && $method === 'POST') {
        $user = require_user();
        if (!isset($_FILES['file'])) json_response(['error'=>'Choose a file to upload.'],422);
        $projectId=(int)$segments[1];
        $query=db()->prepare('SELECT customer_id FROM projects WHERE id=?');
        $query->execute([$projectId]);
        $project=$query->fetch();
        if(!$project)json_response(['error'=>'Project not found.'],404);
        if($user['role']==='customer' && (int)$project['customer_id']!==customer_id_for((int)$user['id']))json_response(['error'=>'You cannot upload to this project.'],403);
        $uploadId=store_upload((int)$user['id'],$_FILES['file'],false);
        db()->prepare('INSERT INTO project_files(project_id,upload_id) VALUES(?,?)')->execute([$projectId,$uploadId]);
        audit($user,'upload','project_file',$uploadId,['project_id'=>$projectId]);
        json_response(['id'=>$uploadId],201);
    }
    if (count($segments) === 2 && $segments[0] === 'files' && ctype_digit($segments[1]) && $method === 'GET') {
        $user = require_user();
        $statement = db()->prepare('SELECT * FROM uploads WHERE id=?');
        $statement->execute([(int) $segments[1]]);
        $file = $statement->fetch();
        if (!$file) json_response(['error' => 'File not found.'], 404);
        $allowed = in_array($user['role'], ['admin','staff'], true)
            || ((int) ($file['owner_id'] ?? 0) === (int) $user['id']);
        if (!$allowed && $file['owner_id'] === null) {
            $check = db()->prepare('SELECT 1 FROM job_applications WHERE cv_upload_id=?');
            $check->execute([(int) $file['id']]);
            $allowed = (bool) $check->fetchColumn() && $user['role'] === 'admin';
        }
        if (!$allowed) json_response(['error' => 'You cannot download this file.'], 403);
        $filePath = uploads_dir() . '/' . $file['stored_name'];
        if (!is_file($filePath)) json_response(['error' => 'Stored file is missing.'], 404);
        header('Content-Type: ' . $file['mime_type']);
        header('Content-Length: ' . filesize($filePath));
        header('Content-Disposition: attachment; filename="' . str_replace(['"',"\r","\n"], '', basename($file['original_name'])) . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($filePath);
        exit;
    }

    if ($method === 'POST' && $segments === ['service-requests']) {
        $user = require_role(['customer']);
        $customerId = customer_id_for((int) $user['id']);
        $subject = clean_text($body['subject'] ?? null, 180, 'Subject');
        $requirements = clean_text($body['requirements'] ?? null, 8000, 'Requirements');
        $serviceId = isset($body['service_id']) && $body['service_id'] !== '' ? (int) $body['service_id'] : null;
        if ($serviceId) {
            $service = db()->prepare('SELECT id FROM services WHERE id=? AND active=1');
            $service->execute([$serviceId]);
            if (!$service->fetchColumn()) json_response(['error' => 'Choose an available service.'], 422);
        }
        $statement = db()->prepare('INSERT INTO service_requests(customer_id,service_id,subject,requirements) VALUES(?,?,?,?)');
        $statement->execute([$customerId,$serviceId,$subject,$requirements]);
        $id = (int) db()->lastInsertId();
        foreach (db()->query("SELECT id FROM users WHERE role_id=(SELECT id FROM roles WHERE name='admin') AND active=1")->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
            notify((int) $adminId, 'New service request', "Request from {$user['full_name']}: $subject");
        }
        audit($user, 'create', 'service_request', $id);
        json_response(['id' => $id, 'status' => 'pending'], 201);
    }
    if ($method === 'POST' && $segments === ['tickets']) {
        $user = require_role(['customer']);
        $subject = clean_text($body['subject'] ?? null, 180, 'Subject');
        $message = clean_text($body['message'] ?? null, 8000, 'Message');
        $customerId = customer_id_for((int) $user['id']);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO support_tickets(customer_id,subject,priority) VALUES(?,?,?)')->execute([$customerId,$subject,'medium']);
        $ticketId = (int) $pdo->lastInsertId();
        $uploadId=null;
        if(isset($_FILES['attachment'])&&$_FILES['attachment']['error']!==UPLOAD_ERR_NO_FILE)$uploadId=store_upload((int)$user['id'],$_FILES['attachment'],false);
        $pdo->prepare('INSERT INTO ticket_replies(ticket_id,author_id,message,upload_id) VALUES(?,?,?,?)')->execute([$ticketId,(int) $user['id'],$message,$uploadId]);
        $pdo->commit();
        foreach ($pdo->query("SELECT id FROM users WHERE role_id=(SELECT id FROM roles WHERE name='admin') AND active=1")->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
            notify((int) $adminId, 'New support ticket', "Ticket #$ticketId: $subject");
        }
        audit($user, 'create', 'support_ticket', $ticketId);
        json_response(['id' => $ticketId, 'status' => 'open'], 201);
    }
    if (count($segments) === 3 && $segments[0] === 'tickets' && ctype_digit($segments[1]) && $segments[2] === 'replies' && $method === 'POST') {
        $user = require_user();
        $ticketId = (int) $segments[1];
        $message = clean_text($body['message'] ?? null, 8000, 'Reply');
        $ticket = db()->prepare('SELECT t.id,c.user_id FROM support_tickets t JOIN customers c ON c.id=t.customer_id WHERE t.id=?');
        $ticket->execute([$ticketId]);
        $record = $ticket->fetch();
        if (!$record) json_response(['error' => 'Ticket not found.'], 404);
        if ($user['role'] === 'customer' && (int) $record['user_id'] !== (int) $user['id']) json_response(['error' => 'You cannot access this ticket.'], 403);
        $pdo = db();
        $uploadId=null;
        if(isset($_FILES['attachment'])&&$_FILES['attachment']['error']!==UPLOAD_ERR_NO_FILE)$uploadId=store_upload((int)$user['id'],$_FILES['attachment'],false);
        $pdo->prepare('INSERT INTO ticket_replies(ticket_id,author_id,message,upload_id) VALUES(?,?,?,?)')->execute([$ticketId,(int) $user['id'],$message,$uploadId]);
        $pdo->prepare('UPDATE support_tickets SET updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$ticketId]);
        if (in_array($user['role'], ['admin','staff'], true)) {
            notify((int) $record['user_id'], 'Support ticket update', "A reply was added to ticket #$ticketId.");
        }
        json_response(['ok' => true], 201);
    }

    if ($method === 'GET' && $segments === ['portal']) {
        $user = require_role(['customer']);
        $customerId = customer_id_for((int) $user['id']);
        $pdo = db();
        $statement = $pdo->prepare('SELECT * FROM projects WHERE customer_id=? ORDER BY created_at DESC');
        $statement->execute([$customerId]);
        $projects = $statement->fetchAll();
        foreach ($projects as &$project) {
            $files=$pdo->prepare('SELECT u.id,u.original_name,u.size_bytes,u.created_at FROM project_files pf JOIN uploads u ON u.id=pf.upload_id WHERE pf.project_id=? ORDER BY u.created_at DESC');
            $files->execute([(int)$project['id']]);
            $project['files']=$files->fetchAll();
            $updates=$pdo->prepare('SELECT message,created_at FROM project_updates WHERE project_id=? ORDER BY created_at DESC LIMIT 20');
            $updates->execute([(int)$project['id']]);
            $project['updates']=$updates->fetchAll();
        }
        unset($project);
        $statement = $pdo->prepare('SELECT sr.*,s.title AS service_title FROM service_requests sr LEFT JOIN services s ON s.id=sr.service_id WHERE sr.customer_id=? ORDER BY sr.created_at DESC');
        $statement->execute([$customerId]);
        $requests = $statement->fetchAll();
        $statement = $pdo->prepare('SELECT * FROM invoices WHERE customer_id=? ORDER BY issue_date DESC');
        $statement->execute([$customerId]);
        $invoices = $statement->fetchAll();
        foreach ($invoices as &$invoice) $invoice = invoice_view($invoice);
        unset($invoice);
        $statement = $pdo->prepare('SELECT * FROM support_tickets WHERE customer_id=? ORDER BY updated_at DESC');
        $statement->execute([$customerId]);
        $tickets = $statement->fetchAll();
        foreach ($tickets as &$ticket) {
            $replies = $pdo->prepare('SELECT tr.id,tr.message,tr.created_at,tr.upload_id,u.full_name,u.role_id FROM ticket_replies tr LEFT JOIN users u ON u.id=tr.author_id WHERE tr.ticket_id=? ORDER BY tr.created_at');
            $replies->execute([(int) $ticket['id']]);
            $ticket['replies'] = $replies->fetchAll();
        }
        unset($ticket);
        json_response(['projects'=>$projects,'service_requests'=>$requests,'invoices'=>$invoices,'tickets'=>$tickets]);
    }

    if ($method === 'POST' && $segments === ['invoices'] && isset($segments[0])) {
        $user = require_role(['customer']);
        json_response(['error' => 'Invoices are created by Iceberry staff.'], 403);
    }
    if (count($segments) === 3 && $segments[0] === 'invoices' && ctype_digit($segments[1]) && $segments[2] === 'payments' && $method === 'POST') {
        $user = require_role(['customer']);
        $customerId = customer_id_for((int) $user['id']);
        $invoiceId = (int) $segments[1];
        $invoice = db()->prepare('SELECT id FROM invoices WHERE id=? AND customer_id=?');
        $invoice->execute([$invoiceId,$customerId]);
        if (!$invoice->fetchColumn()) json_response(['error' => 'Invoice not found.'], 404);
        $amount = filter_var($body['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        if (!$amount || $amount <= 0) json_response(['error' => 'Enter a valid payment amount.'], 422);
        $invoiceStatement=db()->prepare('SELECT * FROM invoices WHERE id=? AND customer_id=?');
        $invoiceStatement->execute([$invoiceId,$customerId]);
        $invoiceView=invoice_view($invoiceStatement->fetch());
        if($amount>round($invoiceView['total']-$invoiceView['paid_amount'],2))json_response(['error'=>'Payment amount cannot exceed the remaining invoice balance.'],422);
        $provider = in_array($body['provider'] ?? '', ['mpesa','manual'], true) ? $body['provider'] : 'manual';
        db()->prepare('INSERT INTO payments(invoice_id,amount,provider,status) VALUES(?,?,?,?)')->execute([$invoiceId,$amount,$provider,'pending']);
        json_response(['status'=>'pending','message'=>'Payment request recorded. It will show as paid only after provider confirmation.'], 201);
    }
    if ($isWebhook) {
        $webhookSecret = getenv('PAYMENT_WEBHOOK_SECRET') ?: '';
        $given = $_SERVER['HTTP_X_PAYMENT_WEBHOOK_SECRET'] ?? '';
        if (strlen($webhookSecret) < 32 || !hash_equals($webhookSecret, $given)) json_response(['error'=>'Unauthorized payment callback.'], 401);
        $reference = clean_text($body['provider_reference'] ?? null, 160, 'Provider reference');
        $status = $body['status'] ?? '';
        if (!in_array($status, ['confirmed','failed'], true)) json_response(['error'=>'Invalid payment result.'], 422);
        $statement = db()->prepare('UPDATE payments SET status=?,provider_reference=?,confirmed_at=CASE WHEN ?="confirmed" THEN CURRENT_TIMESTAMP ELSE NULL END WHERE id=? AND status="pending" AND provider="mpesa"');
        $paymentId = filter_var($body['payment_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$paymentId) json_response(['error'=>'Invalid payment id.'], 422);
        $statement->execute([$status,$reference,$status,$paymentId]);
        if ($statement->rowCount() !== 1) json_response(['error'=>'Pending payment was not found or was already processed.'], 409);
        json_response(['ok'=>true]);
    }

    if ($method === 'GET' && $segments === ['admin','overview']) {
        require_role(['admin','staff']);
        $pdo = db();
        $counts = [
            'customers' => "SELECT COUNT(*) FROM customers",
            'projects' => 'SELECT COUNT(*) FROM projects',
            'active_projects' => "SELECT COUNT(*) FROM projects WHERE status IN ('approved','in_progress','testing')",
            'completed_projects' => "SELECT COUNT(*) FROM projects WHERE status='completed'",
            'service_requests' => "SELECT COUNT(*) FROM service_requests WHERE status IN ('pending','under_review')",
            'invoices' => 'SELECT COUNT(*) FROM invoices',
            'unread_messages' => 'SELECT COUNT(*) FROM contact_messages WHERE read_at IS NULL',
            'new_applications' => "SELECT COUNT(*) FROM job_applications WHERE status='new'",
            'open_tickets' => "SELECT COUNT(*) FROM support_tickets WHERE status NOT IN ('resolved','closed')",
        ];
        $result = [];
        foreach ($counts as $key=>$query) $result[$key] = (int) $pdo->query($query)->fetchColumn();
        $result['outstanding_amount'] = 0.0;
        $allInvoices=$pdo->query('SELECT * FROM invoices')->fetchAll();
        foreach($allInvoices as $invoice){$view=invoice_view($invoice);$result['outstanding_amount']+=max(0.0,$view['total']-$view['paid_amount']);}
        json_response(['overview'=>$result]);
    }
    if (count($segments) >= 2 && $segments[0] === 'admin') {
        $admin = require_role(['admin','staff']);
        handle_admin($segments, $method, $body, $admin);
    }

    json_response(['error' => 'Endpoint not found.'], 404);
} catch (Throwable $error) {
    error_log('Iceberry API error: ' . $error->getMessage());
    json_response(['error' => 'An unexpected server error occurred. Check the server log for details.'], 500);
}

function store_upload(?int $ownerId, array $file, bool $isCv): int
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        json_response(['error' => 'File upload failed.'], 422);
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 5 * 1024 * 1024) {
        json_response(['error' => 'Files must be no larger than 5 MB.'], 422);
    }
    $original = basename((string) $file['name']);
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $allowed = $isCv ? ['pdf','doc','docx'] : ['pdf','png','jpg','jpeg','webp','txt'];
    if (!in_array($extension, $allowed, true)) json_response(['error' => 'This file type is not allowed.'], 422);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']) ?: 'application/octet-stream';
    $mimeAllowed = [
        'pdf' => ['application/pdf'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'webp' => ['image/webp'],
        'txt' => ['text/plain'],
        'doc' => ['application/msword','application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip','application/octet-stream'],
    ];
    if (!in_array($mime, $mimeAllowed[$extension] ?? [], true)) json_response(['error' => 'File content does not match the file extension.'], 422);
    $stored = bin2hex(random_bytes(24)) . '.' . $extension;
    $directory = uploads_dir();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) json_response(['error'=>'Upload storage is unavailable.'], 500);
    if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $stored)) json_response(['error'=>'Could not store uploaded file.'], 500);
    try {
        $statement = db()->prepare('INSERT INTO uploads(owner_id,original_name,stored_name,mime_type,size_bytes) VALUES(?,?,?,?,?)');
        $statement->execute([$ownerId, substr($original,0,240), $stored, $mime, (int) $file['size']]);
    } catch (Throwable $error) {
        @unlink($directory . '/' . $stored);
        throw $error;
    }
    return (int) db()->lastInsertId();
}

function invoice_view(array $invoice): array
{
    $pdo = db();
    $statement = $pdo->prepare('SELECT id,description,quantity,unit_price FROM invoice_items WHERE invoice_id=? ORDER BY id');
    $statement->execute([(int) $invoice['id']]);
    $invoice['items'] = $statement->fetchAll();
    $subtotal = 0.0;
    foreach ($invoice['items'] as $item) $subtotal += (float) $item['quantity'] * (float) $item['unit_price'];
    $invoice['subtotal'] = round($subtotal, 2);
    $invoice['tax_amount'] = round($subtotal * (float) $invoice['tax_rate'] / 100, 2);
    $invoice['total'] = round($subtotal + $invoice['tax_amount'], 2);
    $payments = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=? AND status='confirmed'");
    $payments->execute([(int) $invoice['id']]);
    $invoice['paid_amount'] = round((float) $payments->fetchColumn(), 2);
    $invoice['status'] = $invoice['paid_amount'] >= $invoice['total'] && $invoice['total'] > 0
        ? 'paid'
        : ($invoice['paid_amount'] > 0 ? 'partially_paid' : (strtotime($invoice['due_date']) < time() ? 'overdue' : 'unpaid'));
    return $invoice;
}

function handle_admin(array $segments, string $method, array $body, array $admin): never
{
    if(count($segments)===4&&$segments[1]==='projects'&&ctype_digit($segments[2])&&$segments[3]==='updates'&&$method==='POST'){
        require_permission($admin,'manage_projects');
        $projectId=(int)$segments[2];
        $message=clean_text($body['message']??null,8000,'Update');
        $project=db()->prepare('SELECT customer_id,title FROM projects WHERE id=?');$project->execute([$projectId]);$record=$project->fetch();
        if(!$record)json_response(['error'=>'Project not found.'],404);
        db()->prepare('INSERT INTO project_updates(project_id,author_id,message) VALUES(?,?,?)')->execute([$projectId,(int)$admin['id'],$message]);
        db()->prepare('UPDATE projects SET updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$projectId]);
        if($record['customer_id']){
            $owner=db()->prepare('SELECT user_id FROM customers WHERE id=?');$owner->execute([(int)$record['customer_id']]);
            $userId=$owner->fetchColumn();
            if($userId)notify((int)$userId,'Project update',"There is a new update for {$record['title']}.");
        }
        audit($admin,'create','project_update',$projectId);
        json_response(['ok'=>true],201);
    }
    if(count($segments)===4 && $segments[1]==='employees' && ctype_digit($segments[2]) && $segments[3]==='photo' && $method==='POST'){
        require_permission($admin,'manage_users');
        $employeeId=(int)$segments[2];
        $exists=db()->prepare('SELECT id FROM employees WHERE id=?');$exists->execute([$employeeId]);
        if(!$exists->fetchColumn())json_response(['error'=>'Team profile not found.'],404);
        if(!isset($_FILES['photo']))json_response(['error'=>'Choose a profile photo.'],422);
        $extension=strtolower(pathinfo((string)$_FILES['photo']['name'],PATHINFO_EXTENSION));
        if(!in_array($extension,['jpg','jpeg','png','webp'],true))json_response(['error'=>'Profile photos must be JPG, PNG, or WebP images.'],422);
        $uploadId=store_upload((int)$admin['id'],$_FILES['photo'],false);
        $mime=db()->prepare('SELECT mime_type FROM uploads WHERE id=?');$mime->execute([$uploadId]);
        if(!in_array($mime->fetchColumn(),['image/jpeg','image/png','image/webp'],true))json_response(['error'=>'Profile photos must be JPG, PNG, or WebP images.'],422);
        db()->prepare('UPDATE employees SET photo_upload_id=? WHERE id=?')->execute([$uploadId,$employeeId]);
        audit($admin,'upload','employee_photo',$employeeId);
        json_response(['ok'=>true]);
    }
    if (count($segments) === 2 && $segments[1] === 'audit' && $method === 'GET') {
        if($admin['role']!=='admin')json_response(['error'=>'Only administrators may inspect audit logs.'],403);
        $limit = min(max((int) ($_GET['limit'] ?? 100),1),200);
        $statement = db()->prepare('SELECT a.*,u.full_name AS actor_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id ORDER BY a.created_at DESC LIMIT ?');
        $statement->bindValue(1, $limit, PDO::PARAM_INT);
        $statement->execute();
        json_response(['items'=>$statement->fetchAll()]);
    }
    if (count($segments) === 2 && $segments[1] === 'invoices' && $method === 'GET') {
        require_permission($admin,'manage_invoices');
        $items = db()->query('SELECT i.*,u.full_name AS customer_name,u.email AS customer_email,p.title AS project_title FROM invoices i JOIN customers c ON c.id=i.customer_id JOIN users u ON u.id=c.user_id LEFT JOIN projects p ON p.id=i.project_id ORDER BY i.issue_date DESC LIMIT 200')->fetchAll();
        foreach ($items as &$item) $item = invoice_view($item);
        unset($item);
        json_response(['items'=>$items]);
    }
    if (count($segments) === 2 && $segments[1] === 'invoices' && $method === 'POST') {
        require_permission($admin,'manage_invoices');
        $customerId = filter_var($body['customer_id'] ?? null, FILTER_VALIDATE_INT);
        $number = clean_text($body['invoice_number'] ?? null, 64, 'Invoice number');
        $issue = clean_text($body['issue_date'] ?? date('Y-m-d'), 10, 'Issue date');
        $due = clean_text($body['due_date'] ?? null, 10, 'Due date');
        $tax = filter_var($body['tax_rate'] ?? 0, FILTER_VALIDATE_FLOAT);
        $items = $body['items'] ?? null;
        if (!$customerId || !is_array($items) || count($items) < 1 || count($items) > 100) json_response(['error'=>'Choose a customer and provide invoice items.'],422);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$issue) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$due)) json_response(['error'=>'Use valid YYYY-MM-DD invoice dates.'],422);
        if ($tax === false || $tax < 0 || $tax > 100) json_response(['error'=>'Tax rate must be between 0 and 100.'],422);
        $pdo=db();
        $pdo->beginTransaction();
        try {
            $statement=$pdo->prepare('INSERT INTO invoices(customer_id,project_id,invoice_number,currency,tax_rate,issue_date,due_date,notes) VALUES(?,?,?,?,?,?,?,?)');
            $projectId=isset($body['project_id']) && $body['project_id']!=='' ? (int)$body['project_id'] : null;
            $statement->execute([$customerId,$projectId,$number,clean_text($body['currency']??'KES',3,'Currency'),$tax,$issue,$due,clean_text($body['notes']??'',2000,'Notes',false)]);
            $invoiceId=(int)$pdo->lastInsertId();
            $insert=$pdo->prepare('INSERT INTO invoice_items(invoice_id,description,quantity,unit_price) VALUES(?,?,?,?)');
            foreach($items as $item){
                if(!is_array($item)) json_response(['error'=>'Invalid invoice line item.'],422);
                $description=clean_text($item['description']??null,240,'Item description');
                $quantity=filter_var($item['quantity']??null,FILTER_VALIDATE_FLOAT);
                $price=filter_var($item['unit_price']??null,FILTER_VALIDATE_FLOAT);
                if(!$quantity || $quantity<=0 || $quantity>100000 || $price===false || $price<0 || $price>1_000_000_000) json_response(['error'=>'Enter a valid quantity and unit price.'],422);
                $insert->execute([$invoiceId,$description,$quantity,$price]);
            }
            $pdo->commit();
        } catch(Throwable $error) {
            if($pdo->inTransaction())$pdo->rollBack();
            if($error instanceof PDOException && str_contains($error->getMessage(),'UNIQUE')) json_response(['error'=>'Invoice number already exists.'],409);
            throw $error;
        }
        audit($admin,'create','invoice',$invoiceId);
        $customerUser=db()->prepare('SELECT user_id FROM customers WHERE id=?');$customerUser->execute([$customerId]);
        $ownerId=$customerUser->fetchColumn();
        if($ownerId)notify((int)$ownerId,'New invoice issued',"Invoice $number is now available in your portal.");
        json_response(['invoice'=>invoice_view(['id'=>$invoiceId,'customer_id'=>$customerId,'invoice_number'=>$number,'currency'=>$body['currency']??'KES','tax_rate'=>$tax,'issue_date'=>$issue,'due_date'=>$due,'notes'=>$body['notes']??''])],201);
    }
    if(count($segments)===3&&$segments[1]==='invoices'&&ctype_digit($segments[2])&&$method==='PATCH'){
        require_permission($admin,'manage_invoices');
        $invoiceId=(int)$segments[2];
        $statement=db()->prepare('SELECT * FROM invoices WHERE id=?');$statement->execute([$invoiceId]);$invoice=$statement->fetch();
        if(!$invoice)json_response(['error'=>'Invoice not found.'],404);
        $paid=db()->prepare("SELECT COUNT(*) FROM payments WHERE invoice_id=? AND status='confirmed'");$paid->execute([$invoiceId]);
        $hasConfirmedPayment=(int)$paid->fetchColumn()>0;
        if(isset($body['items'])&&$hasConfirmedPayment)json_response(['error'=>'Line items cannot change after a payment has been confirmed.'],409);
        $currency=clean_text($body['currency']??$invoice['currency'],3,'Currency');
        $tax=filter_var($body['tax_rate']??$invoice['tax_rate'],FILTER_VALIDATE_FLOAT);
        if($tax===false||$tax<0||$tax>100)json_response(['error'=>'Tax rate must be between 0 and 100.'],422);
        $issue=clean_text($body['issue_date']??$invoice['issue_date'],10,'Issue date');
        $due=clean_text($body['due_date']??$invoice['due_date'],10,'Due date');
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$issue)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$due))json_response(['error'=>'Use valid YYYY-MM-DD invoice dates.'],422);
        $pdo=db();$pdo->beginTransaction();
        try{
            $pdo->prepare('UPDATE invoices SET currency=?,tax_rate=?,issue_date=?,due_date=?,notes=? WHERE id=?')->execute([$currency,$tax,$issue,$due,clean_text($body['notes']??$invoice['notes'],2000,'Notes',false),$invoiceId]);
            if(isset($body['items'])){
                if(!is_array($body['items'])||count($body['items'])<1||count($body['items'])>100)json_response(['error'=>'Provide between 1 and 100 line items.'],422);
                $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id=?')->execute([$invoiceId]);
                $insert=$pdo->prepare('INSERT INTO invoice_items(invoice_id,description,quantity,unit_price) VALUES(?,?,?,?)');
                foreach($body['items'] as $item){
                    $description=clean_text($item['description']??null,240,'Item description');
                    $quantity=filter_var($item['quantity']??null,FILTER_VALIDATE_FLOAT);
                    $price=filter_var($item['unit_price']??null,FILTER_VALIDATE_FLOAT);
                    if(!$quantity||$quantity<=0||$price===false||$price<0)json_response(['error'=>'Enter a valid quantity and unit price.'],422);
                    $insert->execute([$invoiceId,$description,$quantity,$price]);
                }
            }
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        audit($admin,'update','invoice',$invoiceId);
        json_response(['invoice'=>invoice_view(array_merge($invoice,['currency'=>$currency,'tax_rate'=>$tax,'issue_date'=>$issue,'due_date'=>$due]))]);
    }
    if (count($segments) === 3 && $segments[1] === 'invoices' && ctype_digit($segments[2]) && $method === 'DELETE') {
        require_permission($admin,'manage_invoices');
        $paid=db()->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=? AND status='confirmed'");
        $paid->execute([(int)$segments[2]]);
        if((float)$paid->fetchColumn()>0)json_response(['error'=>'An invoice with confirmed payments cannot be deleted.'],409);
        db()->prepare('DELETE FROM invoices WHERE id=?')->execute([(int)$segments[2]]);
        audit($admin,'delete','invoice',(int)$segments[2]);
        json_response(['ok'=>true]);
    }
    if (count($segments) === 2 && $segments[1] === 'customers' && $method === 'GET') {
        require_permission($admin,'manage_users');
        $items=db()->query("SELECT c.id AS customer_id,c.organization,c.address,u.id AS user_id,u.full_name,u.email,u.phone,u.active,u.created_at FROM customers c JOIN users u ON u.id=c.user_id ORDER BY u.created_at DESC LIMIT 200")->fetchAll();
        json_response(['items'=>$items]);
    }
    if (count($segments) === 3 && $segments[1] === 'customers' && ctype_digit($segments[2]) && in_array($method,['PATCH','PUT'],true)) {
        require_permission($admin,'manage_users');
        $id=(int)$segments[2];
        $organization=clean_text($body['organization']??'',160,'Organization',false);
        $address=clean_text($body['address']??'',500,'Address',false);
        db()->prepare('UPDATE customers SET organization=?,address=? WHERE id=?')->execute([$organization,$address,$id]);
        if(isset($body['full_name'])||isset($body['phone'])||isset($body['active'])){
            $userId=(int)db()->query('SELECT user_id FROM customers WHERE id='.(int)$id)->fetchColumn();
            $current=db()->prepare('SELECT full_name,phone,active FROM users WHERE id=?');$current->execute([$userId]);$record=$current->fetch();
            if($record){
                $name=clean_text($body['full_name']??$record['full_name'],120,'Name');
                $phone=clean_text($body['phone']??$record['phone'],32,'Phone',false);
                $active=isset($body['active'])?(int)(bool)$body['active']:(int)$record['active'];
                db()->prepare('UPDATE users SET full_name=?,phone=?,active=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$name,$phone,$active,$userId]);
            }
        }
        audit($admin,'update','customer',$id);
        json_response(['ok'=>true]);
    }
    if (count($segments) === 2 && $segments[1] === 'settings' && $method === 'GET') {
        require_permission($admin,'manage_settings');
        $settings=db()->query('SELECT key,value FROM website_settings ORDER BY key')->fetchAll();
        json_response(['settings'=>array_column($settings,'value','key')]);
    }
    if (count($segments) === 3 && $segments[1] === 'settings' && in_array($method,['PUT','PATCH'],true)) {
        require_permission($admin,'manage_settings');
        $key=$segments[2];
        $allowed=['company_name','company_email','whatsapp_number','currency','business_hours','address','social_linkedin','social_instagram','social_facebook','logo_url'];
        if(!in_array($key,$allowed,true))json_response(['error'=>'Setting cannot be changed.'],422);
        $value=clean_text($body['value']??null,500,'Setting value',false);
        if($key==='company_email')$value=valid_email($value);
        db()->prepare('INSERT INTO website_settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value')->execute([$key,$value]);
        audit($admin,'update','setting',null,['key'=>$key]);
        json_response(['ok'=>true]);
    }

    $resource = $segments[1] ?? '';
    if (!isset(admin_resources()[$resource])) json_response(['error'=>'Unknown admin module.'],404);
    require_permission($admin,admin_permission($resource));
    $config = admin_resources()[$resource];
    if (count($segments) === 2 && $method === 'GET') {
        $query=$config['list'];
        $items=db()->query($query)->fetchAll();
        json_response(['items'=>$items]);
    }
    $id = count($segments) === 3 && ctype_digit($segments[2]) ? (int)$segments[2] : null;
    if ($method === 'POST' && !$id) {
        $newId=create_admin_record($resource,$body,$admin);
        json_response(['id'=>$newId,'ok'=>true],201);
    }
    if (in_array($method,['PUT','PATCH'],true) && $id) {
        update_admin_record($resource,$id,$body,$admin);
        json_response(['ok'=>true]);
    }
    if ($method === 'DELETE' && $id) {
        $pdo=db();
        if($resource==='users')json_response(['error'=>'Deactivate accounts with the Active setting so billing and project history stay intact.'],409);
        if($resource==='users'){
            if($id===(int)$admin['id'])json_response(['error'=>'You cannot delete your own signed-in account.'],409);
            $role=$pdo->prepare("SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?");$role->execute([$id]);
            if($role->fetchColumn()==='admin'){
                $admins=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_id=(SELECT id FROM roles WHERE name='admin') AND active=1")->fetchColumn();
                $target=$pdo->prepare('SELECT active FROM users WHERE id=?');$target->execute([$id]);$isActive=(int)$target->fetchColumn();
                if($isActive&&$admins<=1)json_response(['error'=>'The last active admin cannot be deleted.'],409);
            }
        }
        $table=$config['table'];
        $pdo->prepare("DELETE FROM $table WHERE id=?")->execute([$id]);
        audit($admin,'delete',$resource,$id);
        json_response(['ok'=>true]);
    }
    json_response(['error'=>'Unsupported admin operation.'],405);
}

function admin_permission(string $resource): string
{
    return match($resource){
        'services'=>'manage_services',
        'projects','service-requests'=>'manage_projects',
        'users','customers','employees'=>'manage_users',
        'blog-posts','jobs'=>'manage_content',
        'contact-messages'=>'manage_messages',
        'job-applications'=>'manage_applications',
        'tickets'=>'manage_tickets',
        default=>'manage_settings',
    };
}

function admin_resources(): array
{
    return [
        'services'=>['table'=>'services','list'=>'SELECT * FROM services ORDER BY id','fields'=>['title','description','category','active','slug']],
        'projects'=>['table'=>'projects','list'=>'SELECT p.*,c.organization,u.full_name AS customer_name FROM projects p LEFT JOIN customers c ON c.id=p.customer_id LEFT JOIN users u ON u.id=c.user_id ORDER BY p.created_at DESC LIMIT 200','fields'=>['customer_id','title','description','category','technologies','status','is_demo','start_date','due_date']],
        'users'=>['table'=>'users','list'=>"SELECT u.id,u.full_name,u.email,u.phone,u.active,u.created_at,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id ORDER BY u.created_at DESC LIMIT 200",'fields'=>['full_name','email','phone','active']],
        'blog-posts'=>['table'=>'blog_posts','list'=>'SELECT * FROM blog_posts ORDER BY created_at DESC LIMIT 200','fields'=>['title','slug','excerpt','body','published']],
        'jobs'=>['table'=>'job_vacancies','list'=>'SELECT * FROM job_vacancies ORDER BY created_at DESC LIMIT 200','fields'=>['title','location','employment_type','description','requirements','active']],
        'contact-messages'=>['table'=>'contact_messages','list'=>'SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT 200','fields'=>['read_at']],
        'job-applications'=>['table'=>'job_applications','list'=>'SELECT a.*,j.title AS vacancy_title FROM job_applications a LEFT JOIN job_vacancies j ON j.id=a.vacancy_id ORDER BY a.created_at DESC LIMIT 200','fields'=>['status']],
        'tickets'=>['table'=>'support_tickets','list'=>'SELECT t.*,u.full_name AS customer_name,u.email AS customer_email FROM support_tickets t JOIN customers c ON c.id=t.customer_id JOIN users u ON u.id=c.user_id ORDER BY t.updated_at DESC LIMIT 200','fields'=>['status','priority','assigned_to']],
        'service-requests'=>['table'=>'service_requests','list'=>'SELECT r.*,s.title AS service_title,u.full_name AS customer_name,u.email AS customer_email FROM service_requests r LEFT JOIN services s ON s.id=r.service_id JOIN customers c ON c.id=r.customer_id JOIN users u ON u.id=c.user_id ORDER BY r.created_at DESC LIMIT 200','fields'=>['status']],
        'employees'=>['table'=>'employees','list'=>'SELECT e.*,u.full_name,u.email FROM employees e LEFT JOIN users u ON u.id=e.user_id ORDER BY e.id DESC LIMIT 200','fields'=>['user_id','title','bio','photo_upload_id','active']],
    ];
}

function create_admin_record(string $resource,array $body,array $admin): int
{
    $pdo=db();
    if($resource==='users'){
        $email=valid_email($body['email']??null);
        $name=clean_text($body['full_name']??null,120,'Name');
        $password=clean_text($body['password']??null,200,'Password');
        if(strlen($password)<12)json_response(['error'=>'Password must be at least 12 characters.'],422);
        $role=$body['role']??'customer';
        if(!in_array($role,['customer','staff'],true))json_response(['error'=>'Choose a customer or staff role.'],422);
        $roleStatement=$pdo->prepare('SELECT id FROM roles WHERE name=?');$roleStatement->execute([$role]);$roleId=(int)$roleStatement->fetchColumn();
        try{$pdo->prepare('INSERT INTO users(role_id,email,password_hash,full_name,phone) VALUES(?,?,?,?,?)')->execute([$roleId,$email,password_hash($password,PASSWORD_DEFAULT),$name,clean_text($body['phone']??'',32,'Phone',false)]);}
        catch(PDOException $error){if(str_contains($error->getMessage(),'UNIQUE'))json_response(['error'=>'That email is already in use.'],409);throw $error;}
        $id=(int)$pdo->lastInsertId();
        if($role==='customer')$pdo->prepare('INSERT INTO customers(user_id,organization) VALUES(?,?)')->execute([$id,clean_text($body['organization']??'',160,'Organization',false)]);
        audit($admin,'create','user',$id);
        return $id;
    }
    $config=admin_resources()[$resource];
    if($resource==='services'){
        $title=clean_text($body['title']??null,160,'Title');$slug=clean_text(trim((string)($body['slug']??''))?:slugify($title),180,'Slug');
        if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug))json_response(['error'=>'Slug may contain lowercase letters, numbers, and hyphens.'],422);
        $pdo->prepare('INSERT INTO services(slug,title,description,category,active) VALUES(?,?,?,?,?)')->execute([$slug,$title,clean_text($body['description']??null,4000,'Description'),clean_text($body['category']??'Technology',100,'Category'),(int)($body['active']??1)]);
    }elseif($resource==='projects'){
        $pdo->prepare('INSERT INTO projects(customer_id,title,description,category,technologies,status,is_demo,start_date,due_date) VALUES(?,?,?,?,?,?,?,?,?)')->execute([
            optional_int($body['customer_id']??null),clean_text($body['title']??null,180,'Title'),clean_text($body['description']??'',8000,'Description',false),clean_text($body['category']??'',100,'Category',false),clean_text($body['technologies']??'',500,'Technologies',false),enum_value($body['status']??'pending',['pending','under_review','approved','in_progress','testing','completed','cancelled'],'Status'),(int)($body['is_demo']??0),optional_date($body['start_date']??null),optional_date($body['due_date']??null)
        ]);
    }elseif($resource==='blog-posts'){
        $title=clean_text($body['title']??null,180,'Title');$slug=clean_text(trim((string)($body['slug']??''))?:slugify($title),180,'Slug');
        if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$slug))json_response(['error'=>'Slug may contain lowercase letters, numbers, and hyphens.'],422);
        $published=(int)($body['published']??0);
        $pdo->prepare('INSERT INTO blog_posts(title,slug,excerpt,body,author_id,published,published_at) VALUES(?,?,?,?,?,?,?)')->execute([$title,$slug,clean_text($body['excerpt']??'',500,'Excerpt',false),clean_text($body['body']??null,30000,'Article body'),(int)$admin['id'],$published,$published?date('c'):null]);
    }elseif($resource==='jobs'){
        $pdo->prepare('INSERT INTO job_vacancies(title,location,employment_type,description,requirements,active) VALUES(?,?,?,?,?,?)')->execute([clean_text($body['title']??null,180,'Title'),clean_text($body['location']??'',120,'Location',false),clean_text($body['employment_type']??'',80,'Employment type',false),clean_text($body['description']??null,10000,'Description'),clean_text($body['requirements']??'',10000,'Requirements',false),(int)($body['active']??1)]);
    }elseif($resource==='employees'){
        $userId=optional_int($body['user_id']??null);
        $title=clean_text($body['title']??null,120,'Job title');
        $bio=clean_text($body['bio']??'',4000,'Biography',false);
        $pdo->prepare('INSERT INTO employees(user_id,title,bio,active) VALUES(?,?,?,?)')->execute([$userId,$title,$bio,(int)($body['active']??1)]);
    }else{
        json_response(['error'=>'This module does not support creating records.'],405);
    }
    $id=(int)$pdo->lastInsertId();
    audit($admin,'create',$resource,$id);
    return $id;
}

function update_admin_record(string $resource,int $id,array $body,array $admin): void
{
    $pdo=db();
    $config=admin_resources()[$resource];
    if($resource==='contact-messages'){
        if(!array_key_exists('read_at',$body))json_response(['error'=>'Choose whether the message has been read.'],422);
        $statement=$pdo->prepare('UPDATE contact_messages SET read_at=? WHERE id=?');
        $statement->execute([!empty($body['read_at'])?date('c'):null,$id]);
        if($statement->rowCount()===0){$check=$pdo->prepare('SELECT 1 FROM contact_messages WHERE id=?');$check->execute([$id]);if(!$check->fetchColumn())json_response(['error'=>'Message not found.'],404);}
        audit($admin,'update','contact-message',$id);
        return;
    }
    if($resource==='users'){
        $statement=$pdo->prepare('SELECT * FROM users WHERE id=?');$statement->execute([$id]);$existing=$statement->fetch();
        if(!$existing)json_response(['error'=>'User not found.'],404);
        if(isset($body['role'])&&$body['role']!== 'customer'&&$body['role']!=='staff')json_response(['error'=>'Admin role cannot be changed here.'],422);
        $adminRole=(int)$pdo->query("SELECT id FROM roles WHERE name='admin'")->fetchColumn();
        if((int)$existing['role_id']===$adminRole&&isset($body['role']))json_response(['error'=>'Administrator role is managed through protected deployment setup.'],409);
        $roleId=(int)$existing['role_id'];
        if(isset($body['role'])){$r=$pdo->prepare('SELECT id FROM roles WHERE name=?');$r->execute([$body['role']]);$roleId=(int)$r->fetchColumn();}
        $email=isset($body['email'])?valid_email($body['email']):$existing['email'];
        $name=clean_text($body['full_name']??$existing['full_name'],120,'Name');
        $phone=clean_text($body['phone']??$existing['phone'],32,'Phone',false);
        $active=isset($body['active'])?(int)(bool)$body['active']:(int)$existing['active'];
        if($id===(int)$admin['id']&&$active===0)json_response(['error'=>'You cannot deactivate your own signed-in account.'],409);
        if((int)$existing['role_id']===$adminRole&&$active===0){
            $admins=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_id=$adminRole AND active=1")->fetchColumn();
            if($admins<=1)json_response(['error'=>'The last active admin cannot be deactivated.'],409);
        }
        try{$pdo->prepare('UPDATE users SET role_id=?,email=?,full_name=?,phone=?,active=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$roleId,$email,$name,$phone,$active,$id]);}
        catch(PDOException $error){if(str_contains($error->getMessage(),'UNIQUE'))json_response(['error'=>'That email is already in use.'],409);throw $error;}
        if($roleId===(int)$pdo->query("SELECT id FROM roles WHERE name='customer'")->fetchColumn()){
            $pdo->prepare('INSERT OR IGNORE INTO customers(user_id) VALUES(?)')->execute([$id]);
        }
        audit($admin,'update','user',$id);return;
    }
    $values=[];$columns=[];
    foreach($config['fields'] as $field){
        if(!array_key_exists($field,$body))continue;
        $value=$body[$field];
        if(in_array($field,['active','is_demo','published'],true))$value=(int)(bool)$value;
        if($field==='status'){
            $options=match($resource){'projects'=>['pending','under_review','approved','in_progress','testing','completed','cancelled'],'job-applications'=>['new','reviewing','interview','rejected','accepted'],'tickets'=>['open','in_progress','waiting_customer','resolved','closed'],'service-requests'=>['pending','under_review','approved','in_progress','completed','cancelled'],default=>[]};
            $value=enum_value($value,$options,'Status');
        }elseif($field==='priority')$value=enum_value($value,['low','medium','high','urgent'],'Priority');
        elseif($field==='customer_id'||$field==='assigned_to')$value=optional_int($value);
        elseif(in_array($field,['start_date','due_date'],true))$value=optional_date($value);
        elseif($field==='slug'){$value=clean_text($value,180,'Slug');if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/',$value))json_response(['error'=>'Invalid slug.'],422);}
        else $value=clean_text($value,($field==='body'||$field==='description'||$field==='requirements')?30000:5000,ucfirst(str_replace('_',' ',$field)),!in_array($field,['read_at'],true));
        $columns[]="$field=?";$values[]=$value;
    }
    if(!$columns)json_response(['error'=>'No supported fields to update.'],422);
    if($resource==='blog-posts'&&isset($body['published'])){$columns[]='published_at=?';$values[]=(int)$body['published']?date('c'):null;}
    if($resource==='contact-messages'&&array_key_exists('read_at',$body)){$columns=['read_at=?'];$values=[!empty($body['read_at'])?date('c'):null];}
    $values[]=$id;
    $statement=$pdo->prepare('UPDATE '.$config['table'].' SET '.implode(',',$columns).' WHERE id=?');
    $statement->execute($values);
    if($statement->rowCount()===0){
        $check=$pdo->prepare('SELECT 1 FROM '.$config['table'].' WHERE id=?');$check->execute([$id]);
        if(!$check->fetchColumn())json_response(['error'=>'Record not found.'],404);
    }
    audit($admin,'update',$resource,$id);
    if(isset($body['status'])&&in_array($resource,['projects','service-requests','tickets'],true)){
        $query=match($resource){
            'projects'=>'SELECT c.user_id,p.title FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.id=?',
            'service-requests'=>'SELECT c.user_id,r.subject AS title FROM service_requests r JOIN customers c ON c.id=r.customer_id WHERE r.id=?',
            'tickets'=>'SELECT c.user_id,t.subject AS title FROM support_tickets t JOIN customers c ON c.id=t.customer_id WHERE t.id=?',
        };
        $owner=$pdo->prepare($query);$owner->execute([$id]);$record=$owner->fetch();
        if($record)notify((int)$record['user_id'],'Status updated',"{$record['title']} is now {$body['status']}.");
    }
}

function optional_int(mixed $value): ?int
{
    if($value===null||$value==='')return null;
    $result=filter_var($value,FILTER_VALIDATE_INT);
    if($result===false||$result<1)json_response(['error'=>'Invalid record reference.'],422);
    return $result;
}

function optional_date(mixed $value): ?string
{
    if($value===null||$value==='')return null;
    if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))json_response(['error'=>'Enter a valid YYYY-MM-DD date.'],422);
    return $value;
}

function enum_value(mixed $value,array $options,string $label): string
{
    if(!is_string($value)||!in_array($value,$options,true))json_response(['error'=>"Invalid $label."],422);
    return $value;
}

function slugify(string $text): string
{
    $slug=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$text);
    $slug=strtolower((string)$slug);
    $slug=preg_replace('/[^a-z0-9]+/','-',$slug)??'';
    return trim($slug,'-')?:'new-record';
}
