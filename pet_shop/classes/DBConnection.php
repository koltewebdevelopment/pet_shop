<?php
if (!defined('DB_SERVER')) {
    require_once(__DIR__ . '/../initialize.php');
}
require_once(__DIR__ . '/D1Client.php');

class DBConnection
{
    /** @var D1Client */
    public $conn;

    public function __construct()
    {
        if (!isset($this->conn)) {
            $this->conn = new D1Client([
                'account_id' => defined('CLOUDFLARE_ACCOUNT_ID') ? CLOUDFLARE_ACCOUNT_ID : '',
                'api_token' => defined('CLOUDFLARE_API_TOKEN') ? CLOUDFLARE_API_TOKEN : '',
                'database_id' => defined('D1_DATABASE_ID') ? D1_DATABASE_ID : '',
                'api_url' => defined('D1_API_URL') ? D1_API_URL : '',
                'api_secret' => defined('D1_API_SECRET') ? D1_API_SECRET : '',
            ]);

            if ($this->conn->isConfigured()) {
                D1Initializer::ensureInitialized($this->conn);
            } else {
                error_log('[PetShop DBConnection] Cloudflare D1 credentials are missing.');
            }
        }
    }

    public function __destruct()
    {
        if (isset($this->conn) && is_object($this->conn) && method_exists($this->conn, 'close')) {
            $this->conn->close();
        }
    }
}
