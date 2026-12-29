<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$secret = getenv('APP_SECRET') ?: '';
if (strlen($secret) < 32) {
    fwrite(STDERR, "Set APP_SECRET to a random value of at least 32 characters first.\n");
    exit(1);
}
$adminEmail = valid_email(getenv('ADMIN_EMAIL') ?: '');
$adminPassword = getenv('ADMIN_PASSWORD') ?: '';
if (strlen($adminPassword) < 14 || strlen($adminPassword) > 200) {
    fwrite(STDERR, "Set ADMIN_PASSWORD to a unique password between 14 and 200 characters.\n");
    exit(1);
}

$schema = file_get_contents(__DIR__ . '/schema.sql');
if ($schema === false) {
    throw new RuntimeException('Could not read schema.sql.');
}
$pdo = db();
$pdo->exec($schema);
$pdo->beginTransaction();
try {
    $pdo->exec("INSERT OR IGNORE INTO roles(name) VALUES ('admin'),('staff'),('customer')");
    $permissionNames = [
        'manage_users','manage_services','manage_projects','manage_invoices',
        'manage_content','manage_messages','manage_applications','manage_tickets','manage_settings',
    ];
    $insertPermission = $pdo->prepare('INSERT OR IGNORE INTO permissions(name) VALUES(?)');
    foreach ($permissionNames as $permission) {
        $insertPermission->execute([$permission]);
    }
    $adminRole = (int) $pdo->query("SELECT id FROM roles WHERE name='admin'")->fetchColumn();
    $allPermissions = $pdo->query('SELECT id FROM permissions')->fetchAll(PDO::FETCH_COLUMN);
    $grant = $pdo->prepare('INSERT OR IGNORE INTO role_permissions(role_id,permission_id) VALUES(?,?)');
    foreach ($allPermissions as $permissionId) {
        $grant->execute([$adminRole, (int) $permissionId]);
    }
    $staffRole = (int) $pdo->query("SELECT id FROM roles WHERE name='staff'")->fetchColumn();
    $staffPermissions = $pdo->prepare(
        "INSERT OR IGNORE INTO role_permissions(role_id,permission_id)
         SELECT ?,id FROM permissions WHERE name IN ('manage_projects','manage_tickets')"
    );
    $staffPermissions->execute([$staffRole]);

    $services = [
        ['website-development','Website development','Responsive, accessible websites designed for people and business goals.','Development'],
        ['web-application-development','Web application development','Interactive web apps and portals built around business workflows.','Development'],
        ['mobile-application-development','Mobile application development','Mobile applications designed around customer and team needs.','Development'],
        ['software-development','Software development','Purpose-built software tailored to organizational requirements.','Development'],
        ['pos-systems','Point of Sale (POS) systems','Point-of-sale systems for sales, payments, and reporting.','Business systems'],
        ['school-management-systems','School management systems','Tools for school administration, class information, student records, and communication.','Business systems'],
        ['hospital-management-systems','Hospital management systems','Systems for patient information and healthcare administration workflows.','Business systems'],
        ['inventory-management-systems','Inventory management systems','Stock, movement, and replenishment tracking for growing operations.','Business systems'],
        ['ecommerce-development','E-commerce development','Online shopping experiences for products and services.','Development'],
        ['database-design-management','Database design and management','Reliable relational data structures, migrations, and maintenance.','Data'],
        ['it-consultancy','IT consultancy','Technology advice based on organizational goals, budget, and current systems.','Consulting'],
        ['networking-infrastructure','Networking and infrastructure','Network and infrastructure planning, installation, and support.','Infrastructure'],
        ['cybersecurity-services','Cybersecurity services','Security reviews and guidance to help protect systems and data.','Security'],
        ['cloud-computing-solutions','Cloud computing solutions','Cloud services for hosting, access, and growth.','Infrastructure'],
        ['ui-ux-design','UI/UX design','User research and interface design focused on clarity and usability.','Design'],
        ['system-maintenance-support','System maintenance and technical support','Ongoing system maintenance and practical technical support.','Support'],
        ['digital-transformation','Digital transformation','Practical steps to modernize processes and technology.','Consulting'],
        ['business-automation','Business automation','Connected workflows and automation for repetitive business tasks.','Consulting'],
    ];
    $insertService = $pdo->prepare('INSERT OR IGNORE INTO services(slug,title,description,category) VALUES(?,?,?,?)');
    foreach ($services as $service) {
        $insertService->execute($service);
    }
    $settings = [
        'company_name' => 'Iceberry Technology',
        'company_email' => 'ndalilavalentino@ail.com',
        'whatsapp_number' => '07147756336',
        'currency' => 'KES',
        'business_hours' => 'Monday–Friday, 9:00 AM–5:00 PM EAT',
    ];
    $insertSetting = $pdo->prepare('INSERT OR IGNORE INTO website_settings(key,value) VALUES(?,?)');
    foreach ($settings as $key => $value) {
        $insertSetting->execute([$key, $value]);
    }

    $roleId = $adminRole;
    $existingAdmin = $pdo->prepare("SELECT id FROM users WHERE email = ? AND role_id = ?");
    $existingAdmin->execute([$adminEmail, $roleId]);
    if (!$existingAdmin->fetchColumn()) {
        $insertAdmin = $pdo->prepare('INSERT INTO users(role_id,email,password_hash,full_name) VALUES(?,?,?,?)');
        $insertAdmin->execute([$roleId, $adminEmail, password_hash($adminPassword, PASSWORD_DEFAULT), 'Iceberry Administrator']);
    }
    $pdo->commit();
} catch (Throwable $error) {
    $pdo->rollBack();
    throw $error;
}

echo "Iceberry database initialized. Admin account: $adminEmail\n";
