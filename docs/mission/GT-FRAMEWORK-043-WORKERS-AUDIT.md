# GT-FRAMEWORK-043-WORKERS-AUDIT — Auditoria independente do Workers 0.1.0

> **Retomada**
> Feito e provado: defeitos confirmados corrigidos; suíte local e consumidor limpo aprovados; CI 51448668621 verde, 14/14.
> Decisões fechadas: entrega continua at-least-once; não há exactly-once; retries internos do cliente Redis ficam fora da garantia do Workers.
> Bloqueio: nenhum para o veredito P2; a publicação continua fora do escopo desta missão.
> Próximo passo: manter o candidato `8b21e38` como base da missão de release, sem tag nesta etapa.

## 1. Veredito

**APROVADO PARA RELEASE.** Os defeitos reproduzidos nesta auditoria e corrigíveis dentro do Workers foram corrigidos e receberam regressões. O candidato foi homologado na CI Linux/Windows e com os quatro serviços previstos. Não foi criada tag, GitHub Release nem versão no Packagist; esses atos não pertencem à missão de auditoria.

## 2. Escopo e identidade do candidato

- Repositório: `gouveatech/workers`.
- SHA funcional recebido da missão 042: `7844a4179a6a51cee35c8dde65eeceb9886b1053`.
- HEAD recebido para auditoria: `87bf10332cf6f23c595ff8617e3c014bf82d7876`.
- Correções da auditoria: `e4c81388a9f45bb56ff4b272553ccc7059039f4d` e `8b21e3877e654f21298d6f96028641edfbcb1ce3`.
- SHA do candidato funcional aprovado: `8b21e3877e654f21298d6f96028641edfbcb1ce3`.
- Nenhuma dependência publicada foi modificada. Scheduler e Notifications ficaram fora do escopo.

A auditoria partiu das evidências da missão 042 e acrescentou provas adversariais para operações de resultado incerto, falhas de processos, concorrência, adulteração do diretório de controle e falhas de inicialização. A suíte não promete entrega exactly-once.

## 3. Achados, reprodução e correções

| ID | Defeito reproduzido | Correção e regressão |
|---|---|---|
| A1 | Depois de uma falha de renew capturada pelo handler, o `QueueProcessor` ainda podia tentar outra escrita (por exemplo ack, release ou fail) na mesma entrega. Isso permitia mutação adicional após resultado incerto. | `TrackingDriver` agora preserva a primeira falha da entrega e recusa todas as escritas seguintes. Regressão em `ConnectionRecoveryTest::testAHandlerCannotCauseAnotherDriverWriteAfterAnUncertainRenewal`. Casos antes/depois da aplicação cobrem ack, release, fail, dead-letter e renew/retry; a mensagem segue a recuperação por expiração do lease sem repetição da operação incerta. |
| A2 | Dois supervisores com o mesmo ID podiam iniciar concorrentemente; após reinício do mesmo ID, um filho antigo podia interpretar o heartbeat novo como pertencente ao supervisor original. | Lock de sistema operacional por ID e ID aleatório de geração em heartbeat/argumentos dos filhos. Um filho rejeita geração divergente. Regressões com dois supervisores reais, morte abrupta e reinício do mesmo ID em `SupervisorProcessTest`. IDs de worker passaram a carregar 64 bits aleatórios. |
| A3 | A prova real em Ubuntu revelou que filhos herdavam o descritor do `flock`. Após morte abrupta do supervisor, o lock continuava retido por um filho e impedia o supervisor substituto. | O arquivo do lock abre com `fopen(..., 'c+be')`, usando close-on-exec. A regressão `testOldChildrenStopWhenTheSupervisorRestartsWithTheSameId` passou em Ubuntu e Windows para PHP 8.1–8.5. A CI inicial 51447636406 expôs o defeito em Ubuntu; a correção está no commit `8b21e38` e foi confirmada pela CI final. |
| A4 | Pedidos de parada antigos com mesmo timestamp de milissegundo podiam coincidir com uma nova geração; leituras separadas de timestamp e ID também podiam combinar campos de arquivos atômicos diferentes. | Cada pedido recebe `request_id`; a fonte de parada captura a identidade inicial. `ControlDirectory::stopRequest()` lê timestamp e ID num só snapshot. Regressões cobrem pedido obsoleto com timestamp igual e pedido de parada por worker/global. |
| A5 | Symlinks e junctions podiam redirecionar o diretório ou trocar o alvo após a abertura. Verificações genéricas de `is_link()` não reconhecem todas as junctions no PHP 8.5/Windows observado. | O caminho é validado na construção e antes de cada acesso; junctions são reconhecidas por inspeção do alvo de `realpath()`; arquivos de controle que são symlinks são rejeitados. Diretórios POSIX novos usam modo 0700 e diretórios graváveis por grupo/outros são recusados. Regressão Windows cria junction real e confirma que o marcador do alvo permanece intacto após tentativas de redirecionamento. |
| A6 | Escritas concorrentes em Windows podiam colidir nos temporários de `tempnam()` e falhar no rename, deixando gravação incompleta ou falha de publicação. | Temporários agora usam nome aleatório e criação exclusiva (`x+b`), escrita completa e `fflush`, com tentativas limitadas de rename para compartilhamento temporário do Windows. `ControlDirectoryProcessTest::testConcurrentProcessesPublishOnlyCompleteControlFiles` faz dois processos publicarem 200 estados cada, valida JSON completo e ausência de temporários remanescentes. |
| A7 | Falha durante inicialização podia deixar o objeto Worker em estado de execução e recursos/conexão sem limpeza, impedindo reutilização segura. | Inicialização e ciclo de vida agora limpam/resetam em `finally`; falha de amostragem de recursos usa fallback e a falha de observer é isolada. `WorkerLifecycleTest` injeta uma falha única no relógio e executa novamente o mesmo Worker; há também teste de observer lançando exceção. |
| A8 | O supervisor contava e emitia evento `forced_kill` antes de confirmar que o processo realmente havia parado. Uma falha de término podia produzir estatística falsa. | Contador e evento só são atualizados após confirmação de término; falha não confirmada resulta em saída de software. `SupervisorTest::testAFailedTerminationIsNotReportedAsAForcedKill` cobre a falha. |

As regressões foram adicionadas junto das correções. A CI 51447636406 não foi tratada como aprovação: seu resultado em Ubuntu foi usado para localizar a retenção herdada do lock, corrigida antes do candidato aprovado.

## 4. Cobertura adversarial e compatibilidade

- **Leases e recuperação:** `tests/Unit/ConnectionRecoveryTest.php` cobre falhas antes/depois de aplicar, resultados incertos, falha permanente, backoff, limite de recuperação, parada durante espera e preservação do retorno ao lease. A integração exercita ownership e renovação cooperativa nos serviços reais. A camada de tracking impede escrita subsequente após erro da operação.
- **Supervisão:** testes com `proc_open` cobrem concorrência de supervisores, morte do supervisor, filhos órfãos, geração nova, reinício, backoff interrompido por parada e encerramento forçado. A CI executa os testes de processos reais em Ubuntu e Windows.
- **Controle:** testes cobrem traversal por IDs hostis, symlinks/junctions, adulteração/validação de JSON, pedido obsoleto, concorrência e arquivo atômico. A regressão de junction é específica de Windows; POSIX valida modo e gravação proibida em diretório grupo/outros.
- **Isolamento e recursos:** a suíte cobre tenant/contexto entre trabalhos, Fiber com escopo abandonado, exceções de limpeza/observers, límites cooperativos, relógio monotônico, justiça de seleção, espera sem busy polling e mensagens/argumentos hostis. O comportamento cooperativo não interrompe handler bloqueante.
- **Contratos:** consumidor mínimo exercita Workers com Core e Queues 0.1.0; os testes de integração e comandos cobrem Console, Logging, Events e Multitenant sem editar os pacotes publicados. As integrações opcionais continuam opcionais.
- **Segredos:** logs, eventos e estado não incluem payload, token de lease, DSN ou texto da exceção. Argumentos hostis chegam literalmente ao filho sem shell e nomes inválidos são recusados antes de executar.

## 5. Validação

### Local — Windows, PHP 8.5

`composer run check` foi executado no SHA funcional `8b21e38` e terminou com código 0:

- `composer validate --strict`: aprovado.
- Lint: 117 arquivos PHP aprovados.
- PHPUnit: 144 testes, 656 assertions, nenhum teste pulado.
- PHPStan máximo, sem baseline: sem erros.
- Composer audit online: sem advisories.
- Exemplo executável: aprovado.

`php scripts/consumer-check.php` também terminou com código 0: instalação isolada do arquivo de commit, dependências mínimas, validação Composer, audit online, arquivos distribuídos, drenagem de fila SQLite com três jobs, autoload padrão e classmap autoritativo, integrações opcionais e exemplo.

### CI e serviços reais

- CI funcional de referência da missão 042: `51428312871`, aprovada em 14/14.
- CI final da auditoria: **`51448668621`**, concluída com sucesso em **14/14 jobs** no commit `8b21e38`.
- Matriz Linux e Windows: PHP 8.1, 8.2, 8.3, 8.4 e 8.5; PHPUnit/processos, Composer e qualidade.
- Serviços reais em integração: SQLite, MySQL 8.4, PostgreSQL 17 e Redis 7.4.
- Consumidor Composer limpo em Ubuntu e Windows; autoload padrão e autoritativo.
- Code Audit e verificação de metadados Git passaram na CI. `gtaudit.py scan --changed` e `git-meta` locais não encontraram achados antes dos pushes.
- Nenhum teste obrigatório foi marcado como skipped. O teste de sinais POSIX executa suas asserções em Linux; Windows valida a parada pelo diretório de controle e pelo supervisor.

## 6. Limitações e decisões de fronteira

1. A semântica é **at-least-once**. Um processo pode morrer depois do efeito do handler e antes do ack; o lease expira e o trabalho pode voltar. Exactly-once, outbox e coordenação distribuída entre hosts estão fora deste componente.
2. Workers bloqueia novas escritas depois que uma chamada do driver retorna erro, mas não controla tentativas internas do cliente durante a chamada. Em phpredis, configurar `Redis::OPT_MAX_RETRIES` para `0` nas conexões da fila, salvo se a semântica de replay de cada script tiver sido comprovada. A integração com retries padrão prova reconexão transparente quando o socket já estava fechado antes do comando; não prova segurança quando Redis aplicou a mutação e perdeu-se apenas a resposta.
3. Renovação de lease é cooperativa por `LeaseHeartbeat`; um handler bloqueado não tem renovação automática. Limites do worker também são verificados entre jobs. O timeout do supervisor é o limite externo que encerra processo bloqueado.
4. No Windows, a proteção depende da ACL NTFS herdada: provisionar o diretório para escrita apenas pela conta do serviço. O Workers não inspeciona a lista de principais nem modifica ACLs. No POSIX, diretório criado usa 0700 e acesso a diretório grupo/outros gravável é recusado.
5. A parada por console no Windows não equivale a sinais POSIX. Filhos/serviços sem console usam o diretório de controle.
6. Queues 0.1.0 encapsula causas de erro do driver sem SQLSTATE/mensagem, por segurança. Workers não consegue distinguir desconexão de erro permanente; aplica recuperação limitada e expõe esgotamento sem mascarar falha permanente. Não foi reproduzido defeito em dependência publicada.

## 7. Encerramento

O candidato auditado é o commit `8b21e3877e654f21298d6f96028641edfbcb1ce3`, com a CI final 51448668621 verde. A documentação desta missão não altera o runtime. O commit deste relatório e a CI disparada por ele são registrados no histórico Git; nenhum release ou produção foi alterado.

**Veredito explícito: APROVADO PARA RELEASE.**
