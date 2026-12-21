<?php

error_reporting(E_ALL ^ E_STRICT ^ E_NOTICE);

include(__DIR__ . '/stdlibs/pixframework/Pix/Loader.php');
set_include_path(__DIR__ . '/stdlibs/pixframework/'
    . PATH_SEPARATOR . __DIR__ . '/models'
);

Pix_Loader::registerAutoLoad();

if (file_exists(__DIR__ . '/config.php')) {
    include(__DIR__ . '/config.php');
} elseif (file_exists("/srv/config/twcompany.php")) {
    include("/srv/config/twcompany.php");
}
// TODO: 之後要搭配 geoip
date_default_timezone_set('Asia/Taipei');

if (!getenv('MYSQL_DATABASE_URL')) {
    die('need MYSQL_DATABASE_URL');
}
if (!preg_match('#mysql://([^:]*):([^@]*)@([^/]*)/(.*)#', strval(getenv('MYSQL_DATABASE_URL')), $matches)) {
    die('mysql only');
}

$db = new StdClass;
$db->host = $matches[3];
$db->username = $matches[1];
$db->password = $matches[2];
$db->dbname = $matches[4];
$config = new StdClass;
$config->master = $config->slave = $db;
Pix_Table::setDefaultDb(new Pix_Table_Db_Adapter_MysqlConf(array($config)));
OpenFunAPIHelper::setUsageLogPath('/srv/data/company.g0v.ronny.tw/usage');
// portal MCP 轉送的請求：驗證 X-Internal-Secret 後，usage log 記呼叫端 IP（via=portal-mcp）
// 沒設定 VERIFY_TOKEN_SECRET 時不啟用（getenv 回 false，直接傳給 setInternalSecret 會 TypeError）
if (getenv('VERIFY_TOKEN_SECRET')) {
    OpenFunAPIHelper::setInternalSecret(getenv('VERIFY_TOKEN_SECRET'));
}

