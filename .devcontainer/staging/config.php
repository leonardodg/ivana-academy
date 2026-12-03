<?php
// =============================================================================
// .devcontainer/staging/config.php - STAGING LOCAL (copia da producao)
// =============================================================================
// Montado sobre /var/www/html/config.php por staging/compose.yml. Os dados sao
// de CLIENTES REAIS: tudo que fala com o mundo fica forcado aqui (e tambem
// zerado no banco pelo anonymize.sql), para nao depender de um so lugar.
// =============================================================================

unset($CFG);
global $CFG;
$CFG = new stdClass();

$CFG->dbtype    = 'mariadb';
$CFG->dblibrary = 'native';
$CFG->dbhost    = 'db';
$CFG->dbname    = 'moodle';
$CFG->dbuser    = 'moodle';
$CFG->dbpass    = 'staging';
$CFG->prefix    = 'mdl_';
$CFG->dboptions = ['dbcollation' => 'utf8mb4_bin'];

$CFG->wwwroot   = getenv('MOODLE_URL') ?: 'https://localhost:8543';
$CFG->dataroot  = '/var/www/moodledata';
$CFG->admin     = 'admin';
$CFG->directorypermissions = 02770;

// --- Nunca falar com o mundo -------------------------------------------------
$CFG->noemailever   = true;          // nenhum e-mail sai (nem para os enderecos trocados)
$CFG->cron_enabled  = false;         // tarefas agendadas/adhoc nao rodam (+ CRON_ENABLED=false)
$CFG->smtphosts     = '';
$CFG->smtpuser      = '';
$CFG->smtppass      = '';
$CFG->airnotifierurl       = '';     // push no celular dos alunos
$CFG->airnotifieraccesskey = '';
// Web services so quando for testar a API/MCP (STAGING_WEBSERVICES=1). Os tokens da producao
// sao apagados pelo anonymize.sql; os de teste sao criados localmente (docs/MCP-CLAUDE.md, "Token").
$CFG->enablewebservices    = (int) (bool) getenv('STAGING_WEBSERVICES');
$CFG->enablemobilewebservice = 0;

// reCAPTCHA: as chaves de teste publicas do Google (developers.google.com/recaptcha/docs/faq),
// que funcionam em qualquer dominio (localhost incluso) e sempre validam. A chave real da
// producao nao aceita localhost e nao deve aceitar.
$CFG->recaptchapublickey  = '6LeIxAcTAAAAAJcZVRqyHh4-UIOtB3Ba_-KZsW0C';
$CFG->recaptchaprivatekey = '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe';

// GA4: ID inexistente. A tag carrega (testa a ordem consentimento -> gtag) mas
// nao suja a propriedade de producao. PayPal sem conta.
$CFG->forced_plugin_settings = [
    'theme_moove' => ['googleanalytics' => 'G-STAGING000'],
    'theme_ivana' => ['googleanalytics' => 'G-STAGING000'],
    'enrol_paypal' => ['paypalbusiness' => 'staging@example.invalid'],
];

// Igual a producao (sem debug na tela, sem forcar noindex): o HTML precisa
// ser o mesmo para a auditoria de SEO. Localhost nao e rastreavel.
$CFG->debug        = 0;
$CFG->debugdisplay = 0;

require_once(__DIR__ . '/lib/setup.php');
