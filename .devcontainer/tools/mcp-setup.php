<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Configura o acesso do Claude (MCP) ao Moodle com privilegio minimo. Idempotente.
 *
 * Cria/atualiza: protocolo MCP habilitado, usuario de servico "claude-mcp" (auth webservice),
 * papel "MCP Claude (matriculas)" no contexto do sistema, servico externo "mcp_ivana"
 * (so usuarios autorizados) com as funcoes de matricula/grupos e, com --token, um token
 * gravado num arquivo 0600 (nunca impresso na tela).
 *
 * Uso (no container, como www-data):
 *   php .devcontainer/tools/mcp-setup.php --check
 *   php .devcontainer/tools/mcp-setup.php --apply [--token=/caminho/arquivo] [--validdays=365]
 *
 * Detalhes: .devcontainer/docs/MCP-CLAUDE.md
 *
 * @package    webservice_mcp
 * @copyright  2026 Ivana Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/webservice/lib.php');

[$options, $unrecognized] = cli_get_params(
    ['check' => false, 'apply' => false, 'token' => '', 'validdays' => 365, 'help' => false],
    ['h' => 'help']
);
if ($unrecognized || $options['help'] || (!$options['check'] && !$options['apply'])) {
    cli_writeln("Uso: php .devcontainer/tools/mcp-setup.php --check | --apply [--token=ARQUIVO] [--validdays=365]");
    exit($unrecognized ? 1 : 0);
}

const MCP_USERNAME = 'claude-mcp';
const MCP_ROLE_SHORTNAME = 'mcpclaude';
const MCP_SERVICE_SHORTNAME = 'mcp_ivana';

/** Funcoes expostas ao Claude. So leitura + matricular + grupos. Nada de excluir/desmatricular. */
const MCP_FUNCTIONS = [
    'core_webservice_get_site_info',
    // Cursos.
    'core_course_get_courses_by_field',
    'core_course_search_courses',
    'core_course_get_categories',
    // Alunos.
    'core_user_get_users_by_field',
    'core_user_get_users',
    // Matriculas.
    'core_enrol_get_course_enrolment_methods',
    'core_enrol_get_enrolled_users',
    'core_enrol_get_users_courses',
    'enrol_manual_enrol_users',
    // Turmas (grupos).
    'core_group_get_course_groups',
    'core_group_get_group_members',
    'core_group_create_groups',
    'core_group_add_group_members',
];

/** Capacidades do papel (contexto do sistema). */
const MCP_CAPABILITIES = [
    'webservice/mcp:use',
    // Ver cursos e categorias (inclusive ocultos) sem estar inscrito.
    'moodle/course:view',
    'moodle/course:viewhiddencourses',
    'moodle/category:viewcourselist',
    'moodle/category:viewhiddencategories',
    // Ver alunos e participantes.
    'moodle/user:viewdetails',
    'moodle/user:viewalldetails',
    'moodle/user:viewhiddendetails',
    'moodle/course:useremail',
    'moodle/course:viewparticipants',
    'moodle/course:enrolreview',
    'moodle/site:viewparticipants',
    'moodle/site:viewuseridentity',
    'moodle/site:accessallgroups',
    // Matricular (so via inscricao manual; o papel so pode atribuir "student").
    'enrol/manual:enrol',
    'moodle/role:assign',
    // Turmas.
    'moodle/course:managegroups',
];

$apply = (bool) $options['apply'];
$ok = true;
$say = static function (string $status, string $msg) use (&$ok): void {
    if ($status === 'FALTA') {
        $ok = false;
    }
    cli_writeln(str_pad("[$status]", 9) . $msg);
};

// 1. Web services + protocolo MCP + auth webservice --------------------------------------
if (empty($CFG->enablewebservices)) {
    $apply ? set_config('enablewebservices', 1) : null;
    $say($apply ? 'FEITO' : 'FALTA', 'Habilitar web services');
} else {
    $say('OK', 'Web services habilitados');
}
$protocols = array_filter(explode(',', (string) get_config('core', 'webserviceprotocols')));
if (!in_array('mcp', $protocols, true)) {
    if ($apply) {
        $protocols[] = 'mcp';
        set_config('webserviceprotocols', implode(',', $protocols));
    }
    $say($apply ? 'FEITO' : 'FALTA', 'Protocolo MCP habilitado (hoje: ' . (implode(',', $protocols) ?: '-') . ')');
} else {
    $say('OK', 'Protocolo MCP habilitado (' . implode(',', $protocols) . ')');
}
if (!is_enabled_auth('webservice')) {
    if ($apply) {
        $auths = array_filter(explode(',', (string) get_config('core', 'auth')));
        $auths[] = 'webservice';
        set_config('auth', implode(',', array_unique($auths)));
        \core\session\manager::gc();
        core_plugin_manager::reset_caches();
    }
    $say($apply ? 'FEITO' : 'FALTA', 'Autenticacao "Web services" habilitada (usuario de servico nao faz login no site)');
} else {
    $say('OK', 'Autenticacao "Web services" habilitada');
}

if (!get_config('webservice_mcp', 'version')) {
    $say('FALTA', 'Plugin webservice_mcp nao instalado: rode admin/cli/upgrade.php antes');
    exit(1);
}
$instructions = 'Moodle da Ivana Academy (ivana.academy). Use para matricular alunos em cursos e turmas. '
    . 'Antes de matricular: ache o aluno por e-mail (core_user_get_users_by_field, field=email) e o curso '
    . '(core_course_search_courses). Matricule com enrol_manual_enrol_users usando roleid do papel student. '
    . 'Turma = grupo do curso (core_group_*). Confirme com a pessoa antes de qualquer escrita.';
if ((string) get_config('webservice_mcp', 'instructions') !== $instructions) {
    $apply ? set_config('instructions', $instructions, 'webservice_mcp') : null;
    $say($apply ? 'FEITO' : 'FALTA', 'Instrucoes do servidor MCP');
} else {
    $say('OK', 'Instrucoes do servidor MCP');
}

// 2. Usuario de servico ----------------------------------------------------------------
$user = $DB->get_record('user', ['username' => MCP_USERNAME, 'mnethostid' => $CFG->mnet_localhost_id, 'deleted' => 0]);
if (!$user) {
    if ($apply) {
        $newuser = (object) [
            'username' => MCP_USERNAME,
            'auth' => 'webservice',
            'firstname' => 'Claude',
            'lastname' => 'MCP',
            'email' => 'claude-mcp@ivana.academy.invalid',
            'emailstop' => 1,
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
            'lang' => 'pt_br',
            'password' => '',
        ];
        $newuser->id = user_create_user($newuser, false, false);
        $user = $DB->get_record('user', ['id' => $newuser->id], '*', MUST_EXIST);
    }
    $say($apply ? 'FEITO' : 'FALTA', 'Usuario de servico "' . MCP_USERNAME . '" (auth webservice)');
} else {
    if ($user->auth !== 'webservice' || $user->suspended) {
        $apply ? $DB->update_record('user', (object) ['id' => $user->id, 'auth' => 'webservice', 'suspended' => 0]) : null;
        $say($apply ? 'FEITO' : 'FALTA', 'Usuario "' . MCP_USERNAME . '": auth webservice, ativo');
    } else {
        $say('OK', 'Usuario de servico "' . MCP_USERNAME . '" (id ' . $user->id . ')');
    }
}

// 3. Papel com privilegio minimo ----------------------------------------------------------
$syscontext = context_system::instance();
$role = $DB->get_record('role', ['shortname' => MCP_ROLE_SHORTNAME]);
if (!$role) {
    if ($apply) {
        $roleid = create_role('MCP Claude (matriculas)', MCP_ROLE_SHORTNAME,
            'Usado so pelo usuario claude-mcp (token do Claude Code). Ver .devcontainer/docs/MCP-CLAUDE.md.');
        set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
        $role = $DB->get_record('role', ['id' => $roleid], '*', MUST_EXIST);
    }
    $say($apply ? 'FEITO' : 'FALTA', 'Papel "' . MCP_ROLE_SHORTNAME . '"');
} else {
    $say('OK', 'Papel "' . MCP_ROLE_SHORTNAME . '" (id ' . $role->id . ')');
}
if ($role) {
    $current = $DB->get_records_menu('role_capabilities',
        ['roleid' => $role->id, 'contextid' => $syscontext->id], '', 'capability, permission');
    foreach (array_unique(MCP_CAPABILITIES) as $cap) {
        if (!get_capability_info($cap)) {
            $say('FALTA', "Capacidade inexistente: $cap");
            continue;
        }
        if (($current[$cap] ?? null) != CAP_ALLOW) {
            $apply ? assign_capability($cap, CAP_ALLOW, $role->id, $syscontext->id, true) : null;
            $say($apply ? 'FEITO' : 'FALTA', "Permitir $cap");
        }
    }
    // Nada alem da lista: remove o que sobrar (alguem mexeu pela interface).
    foreach ($current as $cap => $perm) {
        if (!in_array($cap, MCP_CAPABILITIES, true)) {
            $apply ? unassign_capability($cap, $role->id, $syscontext->id) : null;
            $say($apply ? 'FEITO' : 'FALTA', "Remover capacidade extra $cap");
        }
    }
    // So pode atribuir o papel "student" (nada de professor/gerente).
    $student = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
    $allowed = $DB->get_fieldset_select('role_allow_assign', 'allowassign', 'roleid = ?', [$role->id]);
    if (!in_array($student->id, $allowed)) {
        $apply ? core_role_set_assign_allowed($role->id, $student->id) : null;
        $say($apply ? 'FEITO' : 'FALTA', 'Papel pode atribuir "student"');
    }
    foreach ($allowed as $other) {
        if ((int) $other !== (int) $student->id) {
            $apply ? $DB->delete_records('role_allow_assign', ['roleid' => $role->id, 'allowassign' => $other]) : null;
            $say($apply ? 'FEITO' : 'FALTA', "Remover permissao de atribuir papel id $other");
        }
    }
    if ($user && !user_has_role_assignment($user->id, $role->id, $syscontext->id)) {
        $apply ? role_assign($role->id, $user->id, $syscontext->id) : null;
        $say($apply ? 'FEITO' : 'FALTA', 'Atribuir papel ao usuario de servico (sistema)');
    }
    $apply ? accesslib_clear_role_cache($role->id) : null;
}

// 4. Servico externo ---------------------------------------------------------------------
$service = $DB->get_record('external_services', ['shortname' => MCP_SERVICE_SHORTNAME]);
$serviceattrs = [
    'name' => 'MCP Ivana Academy (Claude)',
    'enabled' => 1,
    'restrictedusers' => 1,
    'requiredcapability' => 'webservice/mcp:use',
    'downloadfiles' => 0,
    'uploadfiles' => 0,
];
if (!$service) {
    if ($apply) {
        $serviceid = $DB->insert_record('external_services', (object) ($serviceattrs + [
            'shortname' => MCP_SERVICE_SHORTNAME, 'timecreated' => time(), 'timemodified' => time(),
        ]));
        $service = $DB->get_record('external_services', ['id' => $serviceid], '*', MUST_EXIST);
    }
    $say($apply ? 'FEITO' : 'FALTA', 'Servico externo "' . MCP_SERVICE_SHORTNAME . '"');
} else {
    $diff = array_filter($serviceattrs, static fn($v, $k) => (string) $service->$k !== (string) $v, ARRAY_FILTER_USE_BOTH);
    if ($diff) {
        $apply ? $DB->update_record('external_services', (object) (['id' => $service->id, 'timemodified' => time()] + $diff)) : null;
        $say($apply ? 'FEITO' : 'FALTA', 'Servico: ajustar ' . implode(', ', array_keys($diff)));
    } else {
        $say('OK', 'Servico externo "' . MCP_SERVICE_SHORTNAME . '" (id ' . $service->id . ')');
    }
}
if ($service) {
    $have = $DB->get_fieldset_select('external_services_functions', 'functionname', 'externalserviceid = ?', [$service->id]);
    foreach (MCP_FUNCTIONS as $fn) {
        if (!$DB->record_exists('external_functions', ['name' => $fn])) {
            $say('FALTA', "Funcao inexistente neste Moodle: $fn");
            continue;
        }
        if (!in_array($fn, $have, true)) {
            $apply ? $DB->insert_record('external_services_functions',
                (object) ['externalserviceid' => $service->id, 'functionname' => $fn]) : null;
            $say($apply ? 'FEITO' : 'FALTA', "Adicionar funcao $fn");
        }
    }
    foreach (array_diff($have, MCP_FUNCTIONS) as $fn) {
        $apply ? $DB->delete_records('external_services_functions',
            ['externalserviceid' => $service->id, 'functionname' => $fn]) : null;
        $say($apply ? 'FEITO' : 'FALTA', "Remover funcao extra $fn");
    }
    if ($user && !$DB->record_exists('external_services_users', ['externalserviceid' => $service->id, 'userid' => $user->id])) {
        $apply ? $DB->insert_record('external_services_users', (object) [
            'externalserviceid' => $service->id, 'userid' => $user->id, 'timecreated' => time(),
        ]) : null;
        $say($apply ? 'FEITO' : 'FALTA', 'Autorizar usuario de servico no servico');
    }
}

// 5. Token (opcional) ----------------------------------------------------------------------
if ($apply && $options['token'] !== '' && $service && $user) {
    $file = $options['token'];
    if (file_exists($file)) {
        cli_error("Ja existe $file - apague-o (ou escolha outro caminho) para gerar um token novo.");
    }
    $validuntil = time() + DAYSECS * (int) $options['validdays'];
    $token = \core_external\util::generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $user->id,
        $syscontext, $validuntil, '', 'Claude Code (MCP) ' . date('Y-m-d'));
    $old = umask(0077);
    file_put_contents($file, $token . "\n");
    umask($old);
    chmod($file, 0600);
    $say('FEITO', "Token gravado em $file (0600), valido ate " . userdate($validuntil, '%d/%m/%Y'));
}
if ($service && $user) {
    $tokens = $DB->count_records('external_tokens', ['externalserviceid' => $service->id, 'userid' => $user->id]);
    $say('INFO', "Tokens ativos deste servico para " . MCP_USERNAME . ": $tokens");
}

cli_writeln($ok || $apply ? 'Concluido.' : 'Ha itens pendentes (rode com --apply).');
exit($ok || $apply ? 0 : 2);
