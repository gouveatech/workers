# GT-FRAMEWORK-042-WORKERS — Implementação do GouveaTech Workers 0.1.0 (P1)

> **Retomada**
> Feito e provado: candidato `gouveatech/workers` 0.1.0 no `main`. SHA funcional `7844a41`, CI 51428312871 verde em 14 de 14 jobs, com MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais.
> Decisões fechadas: toda falha de driver é tratada como infraestrutura, com sequência limitada que só zera após sucesso; ack/release/fail/renew incertos nunca são repetidos; renovação de lease só cooperativa (`LeaseHeartbeat`); no Windows a parada graciosa sem console usa o diretório de controle.
> Bloqueio: nenhum.
> Próximo passo: auditoria independente P2. Sem tag, Release ou Packagist nesta missão.

- **Agente:** Claudinho (Claude Code).
- **Repositório:** https://github.com/gouveatech/workers (`C:\xampp\htdocs\gouveatech\workers`).
- **Commits:** `e47a911` (implementação), `7844a41` (correção da prova de reconexão Redis; **SHA funcional** `7844a4179a6a51cee35c8dde65eeceb9886b1053`) e o commit deste relatório.
- **Veredito do P1:** candidato funcional pronto para a auditoria independente.

## 1. Arquitetura

O Workers consome o Queues 0.1.0 público só pelos contratos dele (`QueueProcessor`, `QueueDriverInterface`, `JobContext`, `RetryPolicyInterface`, middlewares). Não reimplementa reserva, lease, retry nem dead letter. Detalhes em [docs/ARCHITECTURE.md](../ARCHITECTURE.md).

| Camada | Conteúdo |
|---|---|
| Contratos (`src/Contract`) | `ConnectionFactoryInterface`, `MonotonicClockInterface`, `SleeperInterface`, `ResourceMonitorInterface`, `IsolationGuardInterface`, `StopSourceInterface`, `SignalHandlerInterface`, `WorkerObserverInterface`, `SupervisorObserverInterface`, `QueueSelectionInterface`, `ProcessLauncherInterface`, `ProcessHandleInterface` |
| Núcleo | `Worker`, `WorkerOptions`, `WorkerStats`, `WorkerResult`, `WorkerFactory`, `StopToken`, `StopReason`, `WorkerState`, `WorkerMode`, `WorkerExitCode`, `WorkerId`, `QueueOrder` |
| Implementação | `Selection/` (prioridade, round robin, ponderada suave), `Recovery/` (backoff, rastreio da operação do driver), `Lease/LeaseHeartbeat`, `Isolation/CoreScopeGuard`, `Runtime/` (relógio hrtime, espera fatiada, memória) |
| Infraestrutura | `Signal/` (pcntl, console do Windows, nulo), `Control/` (estado, pedidos de parada, heartbeat), `Supervisor/` (supervisor local, `proc_open` com array) |
| Integrações opcionais | Core (`ApplicationWorkerRunner`), Console (`workers:run/once/drain/supervise/stop/status`), Logging (PSR-3), Events (PSR-14), Multitenant (`TenantScopeGuard`) |

Sem estado global mutável e sem service locator: tudo é injetado pelo construtor. Relógio, espera, memória e jitter são injetáveis por `WorkerRuntime`, o que deixa os testes determinísticos.

## 2. Dependências

- Obrigatórias: `gouveatech/core ^0.1.0` e `gouveatech/queues ^0.1.0` (o lock usa core `e03116a` e queues `55edf7a`, ambos públicos). O consumidor limpo instala só `core`, `queues`, `workers` e `psr/container`.
- Opcionais (em `require-dev` e `suggest`): `gouveatech/console ^0.1.1`, `logging`, `events`, `multitenant ^0.1.0`, `psr/log`, `psr/event-dispatcher`, `ext-pcntl`, `ext-redis`.
- Nenhum pacote publicado foi alterado. Não há ciclo: nenhuma dessas bibliotecas referencia o Workers.

## 3. Decisões técnicas

1. **Falhas de driver.** O Queues 0.1.0 encapsula `PDOException` e erros do Redis em `QueueDriverException` sem a causa nem o SQLSTATE. Isso é proposital, para não vazar texto do servidor. O worker então não distingue queda de conexão de erro permanente. Ele reconecta com tentativas limitadas, e a sequência de falhas só zera depois de uma operação bem-sucedida. Assim um erro permanente não fica mascarado: um banco sem tabela sai com 69.
2. **Resultado incerto.** Uma falha em ack, release, fail ou renew pode ter sido aplicada ou não. O worker conta `uncertain_outcomes`, emite `worker.outcome_uncertain`, reconecta e **não repete** a operação. A mensagem volta pela expiração do lease.
3. **Posse do lease.** `LeaseOwnershipException` é contada como `leases_lost`, nunca repetida. Um worker nunca confirma mensagem que não é mais dele.
4. **Renovação.** Não há renovação automática durante handler bloqueante. `LeaseHeartbeat::beat()` usa `JobContext::renewLease()` entre unidades de trabalho e lança `LeaseOwnershipException` quando o lease já foi perdido.
5. **Limites cooperativos.** Memória, jobs, tempo de vida, falhas seguidas e ociosidade são verificados entre jobs. O único limite imposto de fora é o tempo de parada graciosa do supervisor, que encerra o processo.
6. **Sinais.** No POSIX com pcntl: SIGTERM, SIGINT e SIGQUIT; o segundo sinal sai com 128+n. No Windows: Ctrl+C e Ctrl+Break pelo `sapi_windows_set_ctrl_handler`; o segundo evento sai com 130. Um processo sem console (filho supervisionado, serviço) não recebe esses eventos, então a parada graciosa no Windows usa o diretório de controle. A documentação não alega equivalência entre plataformas.
7. **Supervisor.** Saídas 0 e 75 não são falhas; as demais entram numa janela deslizante com backoff exponencial e jitter e, acima do limite, param o pool (70). A parada coordenada grava o pedido de parada, manda SIGTERM onde existe, espera o tempo gracioso e encerra o que sobrou (o supervisor sai com 1 quando precisou encerrar alguém). O heartbeat de 1 s permite que os filhos parem sozinhos (`supervisor_lost`) se o supervisor morrer.
8. **Sem shell.** Os filhos são iniciados com `proc_open()` e array de argumentos, com `bypass_shell`. Argumentos, ids e nomes de fila são validados.
9. **Sem segredos.** Eventos, logs e arquivos de estado trazem ids, contadores, nomes de fila e de operação e nomes de classe de exceção. Nunca payloads, metadados, tokens de lease, DSNs ou mensagens de exceção.

## 4. Observações registradas sobre dependências publicadas

Não encontrei defeito nas dependências. Ficam registrados, como limitações de informação ou de comportamento, e não como defeitos:

- **Queues 0.1.0:** as exceções de driver não carregam a causa (ver 3.1).
- **Queues 0.1.0:** não há ordem FIFO entre mensagens criadas no mesmo milissegundo. Os testes dão a cada mensagem um instante próprio.
- **phpredis:** por padrão o cliente reabre sozinho um socket que encontra fechado antes do comando seguinte (`Redis::OPT_MAX_RETRIES`). A primeira CI (51427005670, `e47a911`) falhou só no caso Redis do teste de reconexão: depois do `CLIENT KILL`, o ack foi aplicado no socket novo e o worker nunca viu falha. O teste estava errado sobre o cliente, não o worker. Agora há duas provas: com `OPT_MAX_RETRIES=0`, a falha chega ao worker, que reconecta e deixa a mensagem voltar; com o cliente padrão, a reconexão é transparente e o job é concluído uma vez. O comportamento está documentado na arquitetura.

## 5. Testes e asserções

| Suíte | Onde | Resultado |
|---|---|---|
| Unitários e processos reais (`phpunit.xml.dist`) | local, PHP 8.5.13 e PHP 8.1.25 (Windows) | **127 testes, 575 asserções**, verde nas duas versões (e três execuções seguidas estáveis em 8.5) |
| Integração com serviços reais (`phpunit.integration.xml.dist`) | CI, PHP 8.5.14 (Ubuntu) | **21 testes, 139 asserções** |
| Integração, só SQLite | local | 7 testes, 32 asserções |

Cobertura por tema:

- **Ciclo de vida, fila vazia, múltiplas filas, prioridade e justiça:** `WorkerLifecycleTest` (16), `QueueSelectionTest` (8 métodos, 33 casos).
- **Sucesso, exceções, retries e dead letter:** `WorkerLifecycleTest`, `DriverIntegrationTest::testLifecycleRetriesAndDeadLetter` nos quatro bancos.
- **Renovação e perda de posse:** `LeaseOwnershipTest` (5) e `testLeaseOwnershipAndCooperativeRenewal` nos quatro bancos.
- **Reconexão:** `ConnectionRecoveryTest` (10: falha antes e depois de aplicar, erro permanente, credenciais redigidas) e corte real do servidor (`KILL`, `pg_terminate_backend`, `CLIENT KILL`).
- **Parada graciosa e limites:** `WorkerLifecycleTest`, `ControlDirectoryTest` (8), `SignalHandlerTest` (3), `WorkerProcessTest`.
- **Supervisor, reinício e falha do supervisor:** `SupervisorTest` (8) e `SupervisorProcessTest` (5).
- **Isolamento de tenant e limpeza de contexto:** `IsolationTest` (7, incluindo Fiber suspensa que deixa escopo aberto).
- **Console e argumentos hostis:** `ConsoleCommandsTest` (7 métodos, 27 casos), `WorkerProcessTest::testHostileQueueNamesAreRejectedBeforeAnythingRuns` e `SupervisorProcessTest::testHostileArgumentsReachTheChildLiterallyWithoutAShell`.

Nenhum teste é pulado (`failOnSkipped`). O teste de SIGTERM, no Windows, não executa asserções: lá a parada graciosa é provada pelo diretório de controle e o encerramento forçado pelo supervisor. No Ubuntu ele exige pcntl e posix; a CI mostrou `pcntl=true posix=true`.

## 6. Evidências de processos reais

Todos com `proc_open`, arquivo SQLite compartilhado localmente e serviços reais na CI:

- **4 processos `workers:drain` concorrentes**, 40 mensagens: cada uma tratada exatamente uma vez (não houve falha), na tentativa 1, por mais de um PID, com a fila vazia no fim. Provado em SQLite, MySQL, PostgreSQL e Redis.
- **Worker morto no meio do job** (SIGKILL / TerminateProcess): a mensagem continua `leased`. Depois da expiração, outro processo a trata na tentativa 2. Provado nos quatro bancos; o payload sintético secreto não aparece na saída.
- **Parada graciosa** por `workers:stop`: o job atual termina, nada mais é reservado, a saída é 0 e o estado final fica `stopped` / `stop_requested`.
- **POSIX:** o primeiro SIGTERM deixa o job terminar; o segundo encerra com 143 e a mensagem continua `leased`.
- **Supervisor:**
  - reinicia um filho que morre (exit 3) e a mensagem volta na tentativa 2;
  - para o pool com 0 quando todos param sozinhos;
  - encerra um filho que ignora o tempo gracioso (sai com 1, `terminated: 1`);
  - com filhos reais que sempre saem com 1, atinge o limite de reinícios (70).
- **Supervisor morto:** os dois filhos param sozinhos com `supervisor_lost`.
- **Argumentos hostis** (`; touch`, `$( )`, crases, `&`, `|`, aspas, `%PATH%`, `^&<>()`, vazio): chegam ao filho literalmente e nenhum arquivo é criado. Nomes de fila hostis saem com 64 antes de qualquer execução.

## 7. Resultados por plataforma e CI

| Verificação | Resultado |
|---|---|
| PHPUnit (unitários e processos) | PHP 8.1 a 8.5 × Ubuntu e Windows: verde |
| PHPStan nível máximo, sem baseline nem ignores | `src`, `tests`, `examples`: 0 erros |
| Lint | 114 arquivos sem erro |
| `composer validate --strict` | ok |
| `composer audit` online | nenhum alerta |
| Consumidor limpo (arquivo `git archive` do HEAD) | local (Windows) e CI (Ubuntu e Windows): dependências mínimas, autoload padrão e autoritativo, integrações opcionais e exemplo |
| Code Audit 1.1.0 e git-meta | 0 achados localmente e na CI |
| Serviços reais | MySQL 8.4, PostgreSQL 17 e Redis 7.4: 21 testes, 139 asserções |

| Execução | Commit | Resultado |
|---|---|---|
| 51427005670 | `e47a911` | 13 de 14. Falhou o caso Redis da reconexão (seção 4), corrigido no commit seguinte |
| 51428312871 | `7844a41` (SHA funcional) | **14 de 14** |

Os únicos avisos são a depreciação do Node 20 nas actions do GitHub.

## 8. Limitações reais

- **Serviços só na CI:** MySQL 8.4, PostgreSQL 17 e Redis 7.4 foram provados só na CI (Ubuntu, PHP 8.5). Aqui só há MariaDB 10.4, e o PHP local não tem pgsql nem redis. Redis Cluster não foi testado.
- **Erros do driver:** o worker não distingue erro transitório de permanente, porque o Queues não expõe a causa (seção 3.1).
- **Limites:** são cooperativos. Um handler bloqueado só é encerrado pelo tempo gracioso do supervisor ou por um segundo sinal.
- **Windows:** não há SIGTERM; a parada graciosa de processo sem console é pelo diretório de controle. Ctrl+C e Ctrl+Break só existem com console.
- **Escopo do supervisor:** é local a um host; não é orquestrador distribuído.
- **Segurança do diretório de controle:** quem consegue escrever nele pode pedir a parada dos workers. Ele deve ser privado à conta que os executa.
- **Entrega:** é pelo menos uma vez; os handlers precisam tolerar repetição.
- **Números da matriz:** o log dos jobs da matriz na CI carrega sob demanda e não mostrou a linha de totais. Por isso o número de asserções por plataforma vem das execuções locais; a CI confirma só o resultado verde.
- **NTFS:** não verifiquei o proprietário dos arquivos criados e não vi nenhuma anomalia de permissão.

## 9. Fora do escopo

Scheduler, Notifications, dashboard, orquestração distribuída e outbox transacional não foram iniciados. Não houve tag, GitHub Release, cadastro no Packagist nem alteração em produção.
