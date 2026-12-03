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
| Setup | `.devcontainer/tools/mcp-setup.php` (idempotente; `--check` não altera nada) |
| CI | `.github/workflows/plugin-ci-mcp.yml` (moodle-plugin-ci: phplint, phpcs, savepoints, PHPUnit) |

## Funções expostas (ferramentas do Claude)

Leitura: `core_webservice_get_site_info`, `core_course_get_courses_by_field`,
`core_course_search_courses`, `core_course_get_categories`, `core_user_get_users_by_field`,
`core_user_get_users`, `core_enrol_get_course_enrolment_methods`, `core_enrol_get_enrolled_users`,
`core_enrol_get_users_courses`, `core_group_get_course_groups`, `core_group_get_group_members`.

Escrita: `enrol_manual_enrol_users`, `core_group_create_groups`, `core_group_add_group_members`.

Para mudar a lista, edite `MCP_FUNCTIONS` / `MCP_CAPABILITIES` no script, abra PR e rode o
`--apply` de novo (ele também **remove** o que estiver sobrando no serviço/papel).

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
**vazio** (sem dados de clientes), `noemailever`. Instalação → `mcp-setup.php --apply` → testes:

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

## Produção — passo a passo (depois do merge e do deploy)

O deploy **não** roda o upgrade. Na VPS (`ssh ivana-moodle-aws`):

```bash
cd /home/admin/devcontainer/production && source common.sh
git -C $CODE_DIR log -1 --oneline                         # é o commit do merge?
ls -lht /backups | head -3                                # backup do dia existe (ou gere um)
moosh admin/cli/upgrade.php --is-pending; echo $?          # 2 = falta instalar o plugin
moosh admin/cli/upgrade.php --non-interactive              # instala webservice_mcp (sem tabelas novas)
moosh .devcontainer/tools/mcp-setup.php --check            # mostra o que vai mudar
moosh .devcontainer/tools/mcp-setup.php --apply            # serviço, papel, usuário, protocolo
moosh admin/cli/purge_caches.php
curl -s -o /dev/null -w '%{http_code}\n' https://ivana.academy/webservice/mcp/server.php   # 405
```

> `--apply` liga o protocolo `mcp` e a autenticação *Web services* e mantém o que já existe
> (o `rest` da loja continua). Não mexe em outros serviços nem tokens.

### Token (segredo — nunca no git, chat ou e-mail)

Gere **na VPS** direto num arquivo 0600 e copie para o Mac por `scp`; depois apague na VPS:

```bash
# VPS
moosh .devcontainer/tools/mcp-setup.php --apply --token=/var/www/moodledata/mcp-token --validdays=365
# Mac
mkdir -p ~/.config && (umask 077; ssh ivana-moodle-aws 'sudo cat /home/admin/moodledata/mcp-token' > ~/.config/ivana-mcp-token)
ssh ivana-moodle-aws 'sudo rm /home/admin/moodledata/mcp-token'
```

Ou pela interface: *Administração do site › Servidor › Web services › Gerenciar tokens ›
Adicionar* (usuário `claude-mcp`, serviço `mcp_ivana`, "Válido até" = 1 ano).

**Revogar:** *Gerenciar tokens* → excluir o token (ou `suspended` no usuário `claude-mcp`).
Uso fica em *Relatórios › Logs* (filtro "Web service"; cada chamada aparece com o nome da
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
