<?php

namespace installer\framework;

use admin\model\AdminModel;
use dbms\DBMS;
use dbms\facade\DataBase;
use dbms\facade\Field;
use dbms\interfaces\ISourceManager;
use dbms\source\SourceRegistry;
use package\model\InstalledPackage;
use PDO;
use setting\Config;
use setting\Settings;

/** Framework installation operations shared by CLI and web entry points. */
class FrameworkInstallService
{
    private string $name;
    private string $hostpath;
    private ?DataBase $database = null;

    public function assertAvailable(): void
    {
        if (DB_TYPE !== '' || file_exists(CONFIG . 'awt_db.php')) {
            throw new \RuntimeException('Database is already set. Installation can not be proceeded for security reasons.');
        }
    }

    /**
     * @param array<string, string> $configuration
     * @return array<string, string> Validated configuration with defaults applied.
     */
    public function validateConfiguration(array $configuration): array
    {
        $this->assertAvailable();

        foreach (['database_type', 'database_name', 'host', 'username', 'password', 'website_name', 'host_path'] as $key) {
            if (!isset($configuration[$key]) || !is_string($configuration[$key])) {
                throw new \InvalidArgumentException("Missing or invalid installation field: {$key}.");
            }
        }

        $configuration['database_type'] = strtolower(trim($configuration['database_type']));
        if (!in_array($configuration['database_type'], ['mysql', 'postgresql', 'sqlite'], true)) {
            throw new \InvalidArgumentException('Invalid database type. Valid options are mysql, postgresql, sqlite.');
        }
        if ($configuration['database_type'] === 'sqlite') {
            $root = defined('ROOT') ? ROOT : dirname(__DIR__, 4);
            $configuration['database_name'] = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'awt_db.sqlite';
        }
        if (trim($configuration['database_name']) === '' || trim($configuration['website_name']) === '') {
            throw new \InvalidArgumentException('Database name and website name must not be empty.');
        }
        if ($configuration['database_type'] !== 'sqlite' && trim($configuration['username']) === '') {
            throw new \InvalidArgumentException('Database username must not be empty.');
        }

        $configuration['host'] = trim($configuration['host']) === '' ? 'localhost' : trim($configuration['host']);
        $configuration['host_path'] = trim($configuration['host_path']) === '' ? '/' : trim($configuration['host_path']);
        return $configuration;
    }

    /** @param array<string, string> $configuration */
    public function install(array $configuration): void
    {
        $this->prepareDatabase($configuration);
        $this->completeInstallation($configuration);
    }

    /** Run migrations without exposing an unfinished installation to normal requests. */
    public function prepareDatabase(array $configuration): void
    {
        $configuration = $this->validateConfiguration($configuration);
        $this->name = $configuration['website_name'];
        $this->hostpath = $configuration['host_path'];
        $this->connectDatabase($configuration);
        $this->migrate();
    }

    public function completeInstallation(array $configuration): void
    {
        $configuration = $this->validateConfiguration($configuration);
        $this->writeDbConfig($configuration['host'], $configuration['database_name'], $configuration['username'], $configuration['password'], $configuration['database_type']);
    }

    /** Reconnect to a database staged by an earlier installer request. */
    public function connectDatabase(array $configuration): PDO
    {
        InstallationRequirements::assertSatisfied($configuration['database_type']);
        if (!$this->testDbConfig($configuration['host'], $configuration['database_name'], $configuration['username'], $configuration['password'], $configuration['database_type'])) {
            throw new \RuntimeException('Could not connect to the database. Check its name, host, and credentials.');
        }
        $pdo = $GLOBALS['shared']['DBEngine']['PDO'];
        $this->database = DataBase::open(dbms: DBMS::configure(['default' => ['options' => ['pdo' => $pdo]]]));
        return $pdo;
    }

    public function database(): DataBase
    {
        return $this->database ??= new DataBase();
    }

    /** @param array{email: string, password: string, username: string, firstname: string, lastname: string} $data */
    public function createAdmin(array $data): void
    {
        $admin = new AdminModel(manual: true, database: $this->database());
        $admin->setEmail($data['email']);
        $admin->setUsername($data['username']);
        $admin->setFirstname($data['firstname']);
        $admin->setLastname($data['lastname']);
        $admin->setPassword($data['password']);
        $admin->setProfilePicture(null);
        $admin->setPermLevel(0);
        $admin->createToken();
        if ($admin->register() === false) {
            throw new \RuntimeException('Admin account creation failed.');
        }
    }

    private function writeDbConfig($host, $database, $username, $password, $type): void {
        $file = CONFIG . 'awt_db.php';

        // Wrap in double quotes, escaping \ " and $ so special characters can't break the generated file
        $q = fn($v) => '"' . addcslashes((string)$v, "\\\"$") . '"';

        $lines = [
            '<?php',
            'const DB_NAME = '     . $q($database) . ';',
            'const DB_HOSTNAME = '     . $q($host === '' ? 'localhost' : $host) . ';',
            'const DB_USERNAME = ' . $q($username) . ';',
            'const DB_PASSWORD = ' . $q($password) . ';',
            'const DB_TYPE = '     . $q($type) . ';',
        ];

        // Publish a complete file atomically, without replacing another installation.
        $temporary = CONFIG . '.awt-db-' . bin2hex(random_bytes(12)) . '.php';
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            throw new \RuntimeException('Failed to write database configuration.');
        }
        $contents = implode(PHP_EOL, $lines) . PHP_EOL;
        try {
            chmod($temporary, 0600);
            if (fwrite($handle, $contents) !== strlen($contents)) {
                throw new \RuntimeException('Failed to write database configuration.');
            }
            fclose($handle);
            $handle = null;
            if (!@link($temporary, $file)) throw new \RuntimeException('Failed to publish database configuration. It may already exist.');
        } finally {
            if (is_resource($handle)) fclose($handle);
            if (is_file($temporary)) unlink($temporary);
        }
    }

    private function testDbConfig($host, $database, $username, $password, $type): bool
    {
        global $shared;
        $host = trim($host) === '' ? 'localhost' : trim($host);
        $dsn = match (strtolower(trim($type))) {
            'mysql' => "mysql:host={$host};dbname={$database}",
            'postgresql', 'pgsql' => "pgsql:host={$host};dbname={$database};connect_timeout=5",
            'sqlite' => "sqlite:{$database}",
            default => null,
        };

        if ($dsn === null) {
            return false;
        }

        try {
            // PDO connects during construction and throws if the connection fails.
            $sqlite = strtolower(trim($type)) === 'sqlite';
            $pdo = new PDO($dsn, $sqlite ? null : $username, $sqlite ? null : $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => !$sqlite,
            ]);
            if ($sqlite) $pdo->exec('PRAGMA foreign_keys = ON');
            $shared['DBEngine']['PDO'] = $pdo;
            return true;
        } catch (\PDOException) {
            return false;
        }
    }


    private function migrate(): void
    {
        $schema = $this->database()->schema();
        if (!$schema instanceof ISourceManager) {
            throw new \RuntimeException('Installation requires a database source manager.');
        }

        $this->migratePackageTable($schema);
        (new SourceRegistry($this->database()))->install();
        $this->migrateStorageTable($schema);
        $this->migrateSettings($schema);
        $this->migrateAdmin($schema);
    }

    private function migratePackageTable(ISourceManager $schema): void
    {
        $defaults = $this->database()->connection()->fieldDefaults();
        $schema->define('awt_package')
            ->field(Field::INT('id')->generated())
            ->field(Field::VARCHAR('name', 255)->index())
            ->field(Field::TEXT('description')->nullable()->default($defaults::null()))
            ->field(Field::TEXT('icon')->nullable()->default($defaults::null()))
            ->field(Field::TEXT('preview_image')->nullable()->default($defaults::null()))
            ->field(Field::VARCHAR('license', 255)->nullable()->default($defaults::null()))
            ->field(Field::VARCHAR('license_url', 255)->nullable()->default($defaults::null()))
            ->field(Field::VARCHAR('author', 128))
            ->field(Field::VARCHAR('version', 128))
            ->field(Field::VARCHAR('minimum_awt_version', 128))
            ->field(Field::VARCHAR('maximum_awt_version', 128)->nullable()->default($defaults::null()))
            ->field(Field::TEXT('dependencies')->nullable()->default($defaults::null()))
            ->field(Field::INT('type')->default($defaults::integer(1)))
            ->field(Field::INT('system_package')->default($defaults::integer(0)))
            ->field(Field::INT('status')->default($defaults::integer(0)))
            ->field(Field::DATETIME('installation_date')->default($defaults::dateTime()))
            ->create();

        $package = new InstalledPackage(database: $this->database());
        $version = FrameworkVersion::current();
        $package->setName("AWT");
        $package->setVersion($version);
        $package->setAuthor("ElStefanos");
        $package->setMinimumAwtVersion($version);
        $package->setMaximumAwtVersion($version);
        $package->setDescription("Advanced Web Tools Framework - This package is used to map storage and settings. This is not the ordinary package and should not be removed.");
        $package->setLicense("GNU General Public License v3.0");
        $package->setIcon("https://github-production-user-asset-6210df.s3.amazonaws.com/46761434/562472824-0aff0cb0-4993-446b-b66e-f6d18350cd45.png?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAVCODYLSA53PQK4ZA%2F20261006%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20261006T130115Z&X-Amz-Expires=300&X-Amz-Signature=0ac601e919a6bd74e81bb8e05fccd12f916d8952a3a542b594bd30da7b35b608&X-Amz-SignedHeaders=host&response-content-type=image%2Fpng");
        $package->setLicenseUrl("https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/blob/main/LICENSE");
        $package->setType(0);
        $package->setSystem(true);
        if ((int) $package->save() !== 1) {
            throw new \RuntimeException('Could not create the framework package with ID 1.');
        }
    }

    private function migrateStorageTable(ISourceManager $schema): void
    {
        $defaults = $this->database()->connection()->fieldDefaults();
        $schema->define('awt_storage')->ownedBy(1)
            ->field(Field::INT('id')->generated())
            ->field(Field::VARCHAR('name', 255)->index())
            ->field(Field::TEXT('path'))
            ->field(Field::TEXT('url')->nullable()->default($defaults::null()))
            ->field(Field::INT('size')->default($defaults::integer(0)))
            ->field(Field::INT('lastModified')->default($defaults::integer(0)))
            ->field(Field::VARCHAR('middleware', 255)->nullable()->default($defaults::null()))
            ->field(Field::INT('ownerId')->nullable()->default($defaults::null())->index())
            ->field(Field::VARCHAR('ownerType', 255)->nullable()->default($defaults::null()))
            ->foreignKey('fk_awt_storage_owner', ['ownerId'], 'awt_package', ['id'], 'CASCADE', 'CASCADE')
            ->create();
    }

    private function migrateSettings(ISourceManager $schema): void
    {
        $defaults = $this->database()->connection()->fieldDefaults();
        $schema->define('awt_setting')->ownedBy(1)
            ->field(Field::INT('id')->generated())
            ->field(Field::INT('package_id')->nullable()->default($defaults::null())->index())
            ->field(Field::VARCHAR('name', 255)->index())
            ->field(Field::VARCHAR('value_type', 16)->default($defaults::string('text')))
            ->field(Field::VARCHAR('value', 255))
            ->field(Field::INT('required_permission_level')->default($defaults::integer(0)))
            ->field(Field::VARCHAR('category', 255)->default($defaults::string('Miscellaneous')))
            ->foreignKey('fk_awt_setting_package', ['package_id'], 'awt_package', ['id'], 'CASCADE', 'CASCADE')
            ->create();

        $s = new Settings($this->database());
        $s->createSetting(1, "Website Name", $this->name, 0, "text", "General");
        $s->createSetting(1, "Hostname Path", $this->hostpath, 0, "text", "General");
        $s->createSetting(1, "Session HTTPS Only", 'true', 0, "boolean", "Security");
        $s->createSetting(1, "Session HTTP Only", 'true', 0, "boolean", "Security");
        $s->createSetting(1, "Session ID Regeneration Time", 900, 0, "number", "Security");
        $s->createSetting(1, "Session SameSite", 'true', 0, "boolean", "Security");
        $s->createSetting(1, "Contact Name", '', 0, "text", "Contact");
        $s->createSetting(1, "Contact Email", '', 0, "text", "Contact");
        $s->createSetting(1, "Phone Number", '', 0, "text", "Contact");
        $s->createSetting(1, "Address", '', 0, "text", "Contact");
        $s->fetchSettings()->initSettings();

        if (defined("SETT_AWT_WEBSITE_NAME")) {
            $val = Config::getConfig("AWT", "website name")->getValue();
            define("WEB_NAME", $val);
        } else {
            define("WEB_NAME", "AWT");
        }

    }

    private function migrateAdmin(ISourceManager $schema): void
    {
        $defaults = $this->database()->connection()->fieldDefaults();
        $schema->define('awt_admin')->ownedBy(1)
            ->field(Field::INT('id')->generated())
            ->field(Field::VARCHAR('username', 255)->unique())
            ->field(Field::VARCHAR('password', 255))
            ->field(Field::VARCHAR('email', 255)->unique())
            ->field(Field::VARCHAR('firstname', 255))
            ->field(Field::VARCHAR('lastname', 255))
            ->field(Field::INT('permission_level')->default($defaults::integer(0)))
            ->field(Field::VARCHAR('token', 255))
            ->field(Field::VARCHAR('profile_picture', 255)->nullable()->default($defaults::null()))
            ->field(Field::VARCHAR('last_logged_ip', 255)->nullable()->default($defaults::null()))
            ->create();
    }
}
