<?php
// CLI-only repeatable migration: adds schema and revokes retired staff links. Back up the database first.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$config=require ($argv[1] ?? __DIR__.'/../config.php');
date_default_timezone_set($config['timezone'] ?? 'Asia/Hong_Kong');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION];
if (!empty($config['db_ssl_ca'])) {
    if (!is_readable($config['db_ssl_ca'])) throw new RuntimeException('SSL CA is unreadable');
    $options[PDO::MYSQL_ATTR_SSL_CA]=$config['db_ssl_ca'];
    $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]=true;
}
$pdo=new PDO('mysql:host='.$config['db_host'].';port='.($config['db_port']?:3306).';dbname='.$config['db_name'].';charset=utf8mb4',$config['db_user'],$config['db_pass'],$options);
$offset=(new DateTimeImmutable())->format('P');
$pdo->exec('SET time_zone = '.$pdo->quote($offset));
$column=function(string $table,string $column,string $definition)use($pdo):void {
    $q=$pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');$q->execute([$table,$column]);
    if (!$q->fetchColumn()) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
};
$pdo->exec(file_get_contents(__DIR__.'/../database/migrate_roles.sql'));
foreach(['is_school_email'=>'TINYINT(1) NOT NULL DEFAULT 0','school_email_verified'=>'TINYINT(1) NOT NULL DEFAULT 0','verified_at'=>'DATETIME NULL','verified_by'=>'INT UNSIGNED NULL','email_verified_at'=>'DATETIME NULL','is_active'=>'TINYINT(1) NOT NULL DEFAULT 1','auth_version'=>'INT UNSIGNED NOT NULL DEFAULT 1']as $name=>$def)$column('users',$name,$def);
foreach(['category'=>"VARCHAR(32) NOT NULL DEFAULT 'Community'",'artwork'=>"VARCHAR(32) NOT NULL DEFAULT 'city'",'image_path'=>'VARCHAR(80) NULL']as $name=>$def)$column('events',$name,$def);
$column('events','original_capacity','INT UNSIGNED NOT NULL DEFAULT 0');
$column('events','refill_count','INT UNSIGNED NOT NULL DEFAULT 0');
$column('events','poster_path','VARCHAR(255) NULL');
$column('events','social_url','VARCHAR(500) NULL');
$pdo->exec('UPDATE events SET original_capacity=capacity WHERE original_capacity=0 OR original_capacity IS NULL');
$q=$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='events' AND COLUMN_NAME='category'");
if(strtolower($q->fetchColumn())!=='varchar(32)')$pdo->exec("ALTER TABLE events MODIFY category VARCHAR(32) NOT NULL DEFAULT 'Community'");
foreach(['music'=>'Music','community'=>'Community','learning'=>'Learning','sports'=>'Sports','social'=>'Social','other'=>'Other']as $old=>$new){$q=$pdo->prepare('UPDATE events SET category=? WHERE BINARY category=?');$q->execute([$new,$old]);}
$q=$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='events' AND COLUMN_NAME='status'");
if(!str_contains($q->fetchColumn(),"'draft'"))$pdo->exec("ALTER TABLE events MODIFY status ENUM('draft','pending','approved','rejected','cancelled','removed') NOT NULL DEFAULT 'pending'");
$column('bookings','checked_in_at','DATETIME NULL');$column('bookings','checked_in_by','INT UNSIGNED NULL');
$pdo->exec("CREATE TABLE IF NOT EXISTS creator_plans (user_id INT UNSIGNED PRIMARY KEY,organisation_name VARCHAR(120) NOT NULL,plan_code ENUM('verified_society','external_monthly') NOT NULL,FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE RESTRICT) ENGINE=InnoDB");
$column('creator_plans','verification_reference','VARCHAR(120) NULL');
$pdo->exec("INSERT IGNORE INTO creator_plans(user_id,organisation_name,plan_code) SELECT user_id,name,'external_monthly' FROM users WHERE role='creator'");
$pdo->exec(file_get_contents(__DIR__.'/../database/release_tables.sql'));
$column('users','deleted_at','DATETIME NULL');
$column('users','must_change_password','TINYINT(1) NOT NULL DEFAULT 0');
$pdo->exec(file_get_contents(__DIR__.'/../database/defense_tables.sql'));
// Retire legacy 24-hour verification links. New 10-minute links have at most 10 minutes remaining, so repeat migrations preserve them.
$pdo->exec("DELETE FROM account_tokens WHERE purpose='verify' AND expires_at > DATE_ADD(NOW(), INTERVAL 10 MINUTE)");
// Revoke pending links from the earlier invitation release; retain its legacy table.
$q=$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='staff_invites'");
if ($q->fetchColumn()) $pdo->exec('DELETE FROM staff_invites');
$pdo->exec("DELETE t FROM account_tokens t JOIN users u ON u.user_id=t.user_id WHERE u.role='staff'");
echo "Migration complete. Existing users, events and bookings preserved.\n";
