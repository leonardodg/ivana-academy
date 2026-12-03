# MCP — Claude Code ↔ Moodle (matrículas e turmas)

O Claude Code fala com o Moodle pelo protocolo **MCP** (plugin `webservice_mcp`) para buscar
alunos e cursos, **matricular alunos** (inscrição manual, papel *student*) e gerenciar
**turmas** (grupos do curso). Nada além disso: não apaga, não desmatricula, não mexe em notas.

| | |
|---|---|
| Plugin | `webservice/mcp` — vendorizado de [onbirdev/moodle-webservice_mcp](https://github.com/onbirdev/moodle-webservice_mcp) **v0.9.0** (`1f11efec`, 18/11/2026, Beta, GPL-3) + 2 patches abaixo |
| Endpoint | `https://ivana.academy/webservice/mcp/server.php` — `POST` JSON-RPC, header `Authorization: Bearer <token>` |
| Serviço externo | `mcp_ivana` — "MCP Ivana Academy (Claude)", só usuários autorizados, exige `webservice/mcp:use` |
| Usuário | `claude-mcp` — auth **Web services** (não faz login no site nem por `login/token.php`) |
| Papel | `mcpclaude` — "MCP Claude (matrículas)", contexto do sistema, **só pode atribuir *student*** |
| Setup | manual, passo a passo (seção "Produção" abaixo) |
| CI | `.github/workflows/plugin-ci-mcp.yml` (moodle-plugin-ci: phplint, phpcs, savepoints, PHPUnit) |

## Funções expostas (ferramentas do Claude)

Leitura: `core_webservice_get_site_info`, `core_course_get_courses_by_field`,
`core_course_search_courses`, `core_course_get_categories`, `core_user_get_users_by_field`,
`core_user_get_users`, `core_enrol_get_course_enrolment_methods`, `core_enrol_get_enrolled_users`,
`core_enrol_get_users_courses`, `core_group_get_course_groups`, `core_group_get_group_members`.

Escrita: `core_user_create_users` (aluno novo; desde 03/12/2026), `enrol_manual_enrol_users`, `core_group_create_groups`, `core_group_add_group_members`.

Para mudar a lista: pela interface do Moodle, e atualize os passos 7 e 11 abaixo.

## Patches da Ivana sobre o upstream (`webservice/mcp/classes/local/server.php`)

1. **GET → 405** (`Allow: POST, OPTIONS`) antes de autenticar. O servidor não oferece stream
   SSE; a especificação MCP (Streamable HTTP) manda responder 405. O upstream devolve 200 com
   JSON e clientes MCP derrubam a conexão (issue upstream
   [#14](https://github.com/onbirdev/moodle-webservice_mcp/issues/14)). Teste:
   `test_get_returns_405_without_authentication`.
2. **Sem CORS** (`Access-Control-Allow-Origin: *` removido). Os clientes não são navegadores;
   nenhuma página de outro domínio deve conseguir chamar o endpoint com um token.

Ao atualizar o plugin: compare com a tag nova do upstream, reaplique os dois patches (se o
upstream ainda não os tiver), rode o PHPUnit e confira o CHANGELOG (a v0.8.0 trouxe uma
correção de **segurança** na autorização de `tools/list`: nunca usar versão < 0.8.0).

```bash
git clone https://github.com/onbirdev/moodle-webservice_mcp.git /tmp/mcp && cd /tmp/mcp
git tag --sort=-v:refname | head; git log --oneline v0.9.0..main
git diff v0.9.0 <tag-nova> -- classes server.php db version.php
```

## Testado localmente (03/12/2026)

Mesma imagem da produção (`leodg/moodle-academy:4.5.15-php8.3`) + código da branch, banco
**vazio** (sem dados de clientes), `noemailever`, configurado com os passos 0–15 abaixo → testes (repetidos no staging, cópia da produção):

| Teste | Resultado |
|---|---|
| `GET` no endpoint | 405, sem headers CORS |
| Token inválido | erro `-32600 invalidtoken` |
| `initialize` / `notifications/initialized` | protocolo `2025-03-26` + instruções / 204 |
| `tools/list` | exatamente as 14 funções do serviço |
| Função fora do serviço (`core_user_delete_users`) | negada (`webservice_access_exception`) |
| Matricular como *student* | ok |
| Matricular como *editingteacher* | **negado** ("permission to assign this role") |
| Criar turma + adicionar aluna matriculada | ok |
| Adicionar à turma quem não está matriculado | **negado** |
| `login/token.php` com o usuário `claude-mcp` | **negado** (`invalidlogin`) |
| **Claude Code real** (`claude -p` + `.mcp.json`) | conectou e listou os matriculados |

## Produção — passo a passo manual (depois do merge e do deploy)

Sem script: cada comando faz uma coisa e imprime o que fez (decisão da Ivana, 03/12/2026).
Todos testados nesta ordem no staging (cópia anonimizada da produção) em 03/12/2026.
Tutorial com as respostas esperadas: <https://claude.ai/artifact/C9uZugBfUErHYo8p5ja7tA>.

### 1. Upgrade (o deploy não roda)

```bash
ssh ivana-moodle-aws
cd /home/admin/devcontainer/production && source common.sh
git -C $CODE_DIR log -1 --oneline                         # é o commit do merge?
/backups/backup.sh && ls -lht /backups | head -3          # backup antes
moosh admin/cli/maintenance.php --enable
moosh admin/cli/upgrade.php --non-interactive              # instala webservice_mcp (sem tabelas novas)
moosh admin/cli/purge_caches.php
moosh admin/cli/maintenance.php --disable
```

### 2. Configuração (passos 0–14)

```bash
# 0. atalhos (valem ate sair da VPS)
mcli() { docker exec -u www-data moodle php "$@"; }
mphp() { docker exec -u www-data moodle php -r "define('CLI_SCRIPT', true); require('/var/www/html/config.php'); $1"; }

# 1. estado atual (esperado: 1 / rest / email)
mcli admin/cli/cfg.php --name=enablewebservices
mcli admin/cli/cfg.php --name=webserviceprotocols
mcli admin/cli/cfg.php --name=auth

# 2. protocolo MCP, mantendo o rest da loja
mcli admin/cli/cfg.php --name=webserviceprotocols --set=rest,mcp

# 3. NAO precisa: a autenticacao "Web services" so vale para login por usuario/senha na API
#    (webservice/lib.php, WEBSERVICE_AUTHMETHOD_USERNAME). Com token ela nao e consultada;
#    testado no staging 03/12/2026: auth=email, token ok, login do claude-mcp recusado.
#    Obrigatorio e o protocolo do passo 2 (sem ele: HTTP 403 mesmo com token valido).

# 4. instrucoes enviadas no initialize (+ conferir id do papel student = 5)
mcli admin/cli/cfg.php --component=webservice_mcp --name=instructions --set="Moodle da Ivana Academy. Use para matricular alunos em cursos e turmas. Ache o aluno por e-mail (core_user_get_users_by_field) e o curso (core_course_search_courses). Matricule com enrol_manual_enrol_users, papel student (roleid 5). Turma = grupo do curso (core_group_*). Confirme com a pessoa antes de qualquer escrita."
mphp 'echo $DB->get_field("role", "id", ["shortname" => "student"]), "\n";'

# 5. usuario claude-mcp (sem senha, e-mail invalido, sem e-mails)
mphp 'require_once($CFG->dirroot . "/user/lib.php");
$id = user_create_user((object) ["username" => "claude-mcp", "auth" => "webservice", "firstname" => "Claude", "lastname" => "MCP",
  "email" => "claude-mcp@ivana.academy.invalid", "emailstop" => 1, "confirmed" => 1, "lang" => "pt_br",
  "mnethostid" => $CFG->mnet_localhost_id], false, false);
echo "usuario criado: id $id\n";'

# 6. papel (so no contexto do sistema)
mphp '$id = create_role("MCP Claude (matriculas)", "mcpclaude", "Usado so pelo usuario claude-mcp (Claude Code).");
set_role_contextlevels($id, [CONTEXT_SYSTEM]);
echo "papel criado: id $id (contexto: sistema)\n";'

# 7. permissoes do papel (17)
mphp '$role = $DB->get_record("role", ["shortname" => "mcpclaude"], "*", MUST_EXIST);
$sistema = context_system::instance();
$permissoes = [
  "webservice/mcp:use",
  "moodle/course:view", "moodle/course:viewhiddencourses",
  "moodle/category:viewcourselist", "moodle/category:viewhiddencategories",
  "moodle/user:viewdetails", "moodle/user:viewalldetails", "moodle/user:viewhiddendetails",
  "moodle/course:useremail", "moodle/course:viewparticipants", "moodle/course:enrolreview",
  "moodle/site:viewparticipants", "moodle/site:viewuseridentity", "moodle/site:accessallgroups",
  "enrol/manual:enrol", "moodle/role:assign",
  "moodle/course:managegroups",
];
foreach ($permissoes as $p) { assign_capability($p, CAP_ALLOW, $role->id, $sistema->id, true); echo "permitir: $p\n"; }'

# 8. o papel so atribui student
mphp '$role = $DB->get_record("role", ["shortname" => "mcpclaude"], "*", MUST_EXIST);
$aluno = $DB->get_record("role", ["shortname" => "student"], "*", MUST_EXIST);
core_role_set_assign_allowed($role->id, $aluno->id);
echo "papel {$role->shortname} pode atribuir: {$aluno->shortname}\n";'

# 9. papel para o claude-mcp no sistema
mphp '$role = $DB->get_record("role", ["shortname" => "mcpclaude"], "*", MUST_EXIST);
$user = $DB->get_record("user", ["username" => "claude-mcp"], "*", MUST_EXIST);
role_assign($role->id, $user->id, context_system::instance()->id);
echo "papel {$role->shortname} atribuido a {$user->username} no sistema\n";'

# 10. servico externo (so autorizados, exige webservice/mcp:use, sem arquivos)
mphp 'require_once($CFG->dirroot . "/webservice/lib.php");
$id = (new webservice())->add_external_service((object) [
  "name" => "MCP Ivana Academy (Claude)", "shortname" => "mcp_ivana", "enabled" => 1,
  "restrictedusers" => 1, "requiredcapability" => "webservice/mcp:use",
  "downloadfiles" => 0, "uploadfiles" => 0]);
echo "servico criado: id $id\n";'

# 11. as 14 funcoes (3 escrevem: enrol_manual_enrol_users, core_group_create_groups, core_group_add_group_members)
mphp 'require_once($CFG->dirroot . "/webservice/lib.php");
$servico = $DB->get_record("external_services", ["shortname" => "mcp_ivana"], "*", MUST_EXIST);
$funcoes = [
  "core_webservice_get_site_info",
  "core_course_get_courses_by_field", "core_course_search_courses", "core_course_get_categories",
  "core_user_get_users_by_field", "core_user_get_users",
  "core_enrol_get_course_enrolment_methods", "core_enrol_get_enrolled_users", "core_enrol_get_users_courses",
  "enrol_manual_enrol_users",
  "core_group_get_course_groups", "core_group_get_group_members", "core_group_create_groups", "core_group_add_group_members",
];
foreach ($funcoes as $f) { (new webservice())->add_external_function_to_service($f, $servico->id); echo "funcao: $f\n"; }'

# 12. autorizar o claude-mcp no servico
mphp 'require_once($CFG->dirroot . "/webservice/lib.php");
$servico = $DB->get_record("external_services", ["shortname" => "mcp_ivana"], "*", MUST_EXIST);
$user = $DB->get_record("user", ["username" => "claude-mcp"], "*", MUST_EXIST);
(new webservice())->add_ws_authorised_user((object) ["externalserviceid" => $servico->id, "userid" => $user->id]);
echo "{$user->username} autorizado no servico {$servico->shortname}\n";'

# 13. caches
mcli admin/cli/purge_caches.php && echo "caches limpos"

# 14. conferir (so leitura) - esperado: ativo=1 so autorizados=1, funcoes 14, permissoes 17, pode atribuir student, auth=webservice, HTTP 405
mphp '$s = $DB->get_record("external_services", ["shortname" => "mcp_ivana"]);
echo "servico: {$s->name} | ativo={$s->enabled} | so autorizados={$s->restrictedusers} | exige={$s->requiredcapability}\n";
echo "funcoes: ", $DB->count_records("external_services_functions", ["externalserviceid" => $s->id]), "\n";
$r = $DB->get_record("role", ["shortname" => "mcpclaude"]);
echo "permissoes do papel: ", $DB->count_records("role_capabilities", ["roleid" => $r->id]), "\n";
echo "pode atribuir: ", implode(",", $DB->get_fieldset_sql("SELECT r.shortname FROM {role_allow_assign} a JOIN {role} r ON r.id = a.allowassign WHERE a.roleid = ?", [$r->id])), "\n";
$u = $DB->get_record("user", ["username" => "claude-mcp"]);
echo "usuario: {$u->username} | auth={$u->auth} | suspenso={$u->suspended}\n";'
curl -s -o /dev/null -w '%{http_code}\n' https://ivana.academy/webservice/mcp/server.php
```

Mudar funções ou permissões depois: pela interface (*Servidor › Web services › Serviços
externos* e *Usuários › Permissões › Definir papéis › MCP Claude (matrículas)*), e atualize esta lista.

### Aluno novo: `core_user_create_users` (adicionado em 03/12/2026)

Testado no staging: cria a conta (auth `manual`, username = e-mail minúsculo, `createpassword: 1`),
a plataforma envia a senha por e-mail na hora (`setnew_password_and_mail`) e força a troca no 1º login.
E-mail repetido é recusado (`allowaccountssameemail = 0`); atualizar/apagar usuário continua bloqueado.
`lang` padrão do site é `es_ar` (BR: `pt_br`). O backup do moodledata não traz `lang/`: no staging só existe `en`.

```bash
# A. permissao de criar usuario (papel passa a ter 18)
mphp '$role = $DB->get_record("role", ["shortname" => "mcpclaude"], "*", MUST_EXIST);
assign_capability("moodle/user:create", CAP_ALLOW, $role->id, context_system::instance()->id, true);
echo "permitir: moodle/user:create\n";'
# B. funcao no servico (passa a ter 15)
mphp 'require_once($CFG->dirroot . "/webservice/lib.php");
$servico = $DB->get_record("external_services", ["shortname" => "mcp_ivana"], "*", MUST_EXIST);
(new webservice())->add_external_function_to_service("core_user_create_users", $servico->id);
echo "funcao: core_user_create_users\n";'
# C. caches
mcli admin/cli/purge_caches.php && echo "caches limpos"
```

### Token (segredo — nunca no git, chat ou e-mail)

Gerado **na VPS** direto num arquivo 0600 (não aparece na tela), copiado para o Mac e apagado da VPS:

```bash
# VPS (com os atalhos do passo 0)
mphp '$servico = $DB->get_record("external_services", ["shortname" => "mcp_ivana"], "*", MUST_EXIST);
$user = $DB->get_record("user", ["username" => "claude-mcp"], "*", MUST_EXIST);
$validade = time() + 365 * DAYSECS;
$token = \core_external\util::generate_token(EXTERNAL_TOKEN_PERMANENT, $servico, $user->id, context_system::instance(), $validade, "", "Claude Code");
umask(0077); file_put_contents("/var/www/moodledata/mcp-token", $token . "\n");
echo "token gravado em /var/www/moodledata/mcp-token, valido ate ", date("d/m/Y", $validade), "\n";'
# Mac
mkdir -p ~/.config && (umask 077; ssh ivana-moodle-aws 'sudo cat /home/admin/moodledata/mcp-token' > ~/.config/ivana-mcp-token)
ssh ivana-moodle-aws 'sudo rm /home/admin/moodledata/mcp-token'
```

Ou pela interface: *Administração do site › Servidor › Web services › Gerenciar tokens ›
Adicionar* (usuário `claude-mcp`, serviço `mcp_ivana`, "Válido até" = 1 ano).

**Revogar:** *Gerenciar tokens* → excluir o token (ou suspender o usuário `claude-mcp`).
Uso fica em *Relatórios › Logs* (usuário `claude-mcp`; cada chamada aparece com o nome da
função, `mcp:tools/list` etc.).

### Claude Code (Mac da Ivana)

```bash
claude mcp add --transport http --scope user moodle-ivana \
  https://ivana.academy/webservice/mcp/server.php \
  --header "Authorization: Bearer $(cat ~/.config/ivana-mcp-token)"
claude mcp list            # moodle-ivana ... ✔ Connected
```

Ferramentas ficam como `mcp__moodle-ivana__<função>`. Toda escrita pede confirmação no Claude
Code (não coloque `enrol_manual_enrol_users` em `allow`).
