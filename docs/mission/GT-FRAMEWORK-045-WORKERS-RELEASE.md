# GT-FRAMEWORK-045-WORKERS-RELEASE — Publicação e homologação pública do Workers 0.1.0

> **Retomada**
> Feito e provado: `v0.1.0` publicada (tag anotada `5b86be7` → `3f75a78`, GitHub Release com ZIP e SHA-256, Packagist). A suíte auditada da tag passou contra o pacote baixado do Packagist: PHP 8.1–8.5 em Ubuntu e Windows, com autoload padrão e autoritativo, e MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais (run 51455345601, 11/11).
> Decisões fechadas: o cadastro no Packagist foi feito pela conta do proprietário, no formulário oficial. Nenhum arquivo funcional mudou depois de `8b21e38`.
> Bloqueio: nenhum.
> Próximo passo: configurar o hook GitHub→Packagist (ação do proprietário), antes da próxima versão.

## 1. Veredito

**PUBLICADO E HOMOLOGADO.** A tag, a Release, o Packagist e a regressão sobre o código distribuído correspondem exatamente ao candidato aprovado na auditoria GT-FRAMEWORK-043.

## 2. Identidade da versão

| Item | Valor |
|---|---|
| SHA funcional aprovado (043) | `8b21e3877e654f21298d6f96028641edfbcb1ce3` |
| HEAD do relatório da auditoria | `3486f9b21665f0c2c46b5fe2b8d9080f12a50843` |
| Commit da tag e da Release | `3f75a787a4aae965db223cf3a926ef1934ab6cf5` (`docs(release): prepare workers v0.1.0`) |
| Objeto da tag anotada `v0.1.0` | `5b86be76469fb8a0abfaa3afd3da02e0eca7e9e0`; tagger Angelo Gouvea `<256850759+angelogouvea-lab@users.noreply.github.com>` |
| Diferença funcional entre `8b21e38` e a tag | nenhuma: `git diff --exit-code` vazio em `composer.json`, `composer.lock`, `src`, `examples`, `tests`, `scripts`, configurações do PHPUnit e do PHPStan e `.gitattributes`. Também é conferido pelo workflow de release antes de publicar. |
| Documentos alterados para a release | `README.md`, `CHANGELOG.md`, `SECURITY.md`, `llms.txt` e o novo `docs/RELEASE-NOTES-v0.1.0.md` |

## 3. Preflight

- **Repositório:** HEAD sincronizado com `origin/main`, árvore limpa, nenhuma tag anterior e nenhuma reserva conflitante.
- **CI de referência:** 51448668621 e 51449954260, ambas verdes.
- **Pacote:** `composer validate --strict` válido, licença MIT, PHP `>=8.1 <8.6`.
- **Dependências:** apenas versões públicas estáveis (`gouveatech/core ^0.1.0` e `gouveatech/queues ^0.1.0`).
- **`export-ignore`:** exclui `.github`, `tests`, `scripts`, `docs/mission`, `composer.lock`, as configurações e `.gtaudit-policy.json`.
- **Contratos da 043:** todos preservados sem alteração de código:
  - `TrackingDriver` recusando escritas depois de um resultado incerto;
  - lock do supervisor com close-on-exec;
  - geração aleatória do supervisor;
  - parada segura;
  - proteção contra symlinks e junctions;
  - escrita atômica dos arquivos de controle;
  - limpeza após erro de inicialização;
  - contagem real de `forced_kill`;
  - isolamento de tenant;
  - renovação cooperativa do lease;
  - entrega at-least-once.
- **Retries internos do phpredis:** já estavam documentados no README, na arquitetura e no guia de IA. Foram acrescentados ao `SECURITY.md` e às notas de release, com a recomendação de `Redis::OPT_MAX_RETRIES = 0` nas conexões de fila.

## 4. GitHub Release

| Item | Valor |
|---|---|
| Endereço | <https://github.com/gouveatech/workers/releases/tag/v0.1.0> (estável, sem draft nem prerelease) |
| Publicação | workflow `.github/workflows/release.yml` (`Stable release`), run 51454337933, com `GITHUB_TOKEN`. Sem PAT. Autor: `github-actions[bot]`. |
| Pré-condições conferidas pelo workflow | tag anotada; alvo `3f75a78`; tag ancestral do commit testado; conteúdo funcional idêntico ao SHA aprovado e ao commit testado |
| ZIP | `gouveatech-workers-v0.1.0.zip`, 101.825 bytes, SHA-256 `03653b16b022a63e20d43b304e409e0e31abc8c0ba551c6004726b94b61ab581` |
| Checksum | `gouveatech-workers-v0.1.0.zip.sha256`; o valor baixado confere com o ZIP baixado |
| Notas | `docs/RELEASE-NOTES-v0.1.0.md` da tag, publicadas como corpo da Release |

A execução seguinte do workflow (run 51455814913) encontrou a Release existente e não a alterou: ela continua única, com a data de publicação original (`2026-12-23T22:34:06Z`). A tag não foi movida e não houve push forçado.

## 5. Packagist

- **Estado anterior:** o pacote não existia (`packagist.org/packages/gouveatech/workers.json` devolvia 404).
- **Cadastro:** feito pelo formulário oficial `packagist.org/packages/submit`, com a sessão da conta do proprietário (`angelogouvea`) e a URL `https://github.com/gouveatech/workers`. Nenhuma credencial foi digitada, pedida ou exposta. O Packagist reconheceu o nome `gouveatech/workers` a partir do `composer.json`. Os nomes parecidos que ele listou (`firehed/workers`, `huasituo/workers`, `osynapsy/workers`) são de terceiros, não forks deste.
- **Indexação:** o `repo.packagist.org/p2/gouveatech/workers.json` serve `v0.1.0`, com `source.reference` e `dist.reference` iguais a `3f75a787a4aae965db223cf3a926ef1934ab6cf5` e o dist no zipball do GitHub desse commit.
- **Atualização automática:** o Packagist avisa que o pacote não se atualiza sozinho, porque falta o hook GitHub→Packagist. Isso não afeta a v0.1.0, que já está indexada. Configurar o hook é uma ação do proprietário.

## 6. Consumidor público (homologação local)

Projeto descartável, com `composer require gouveatech/workers:0.1.0` e nada mais: sem repositório `path` ou VCS, sem alias, sem `dev-main` e sem cópia local.

- **Lock:** `gouveatech/workers v0.1.0`, com source e dist em `3f75a78`. As dependências resolvidas são só `gouveatech/core v0.1.0` (`e03116a`), `gouveatech/queues v0.1.0` (`55edf7a`) e `psr/container 2.0.2`.
- **Composer:** `composer validate --strict` válido e `composer audit --locked` sem avisos, antes e depois das integrações opcionais.
- **Integridade:** os 93 arquivos são idênticos por SHA-256 ao `git archive v0.1.0` nos três lugares:
  - `vendor/gouveatech/workers`;
  - o ZIP da Release;
  - o dist do Packagist (102.057 bytes, SHA-256 `2bcdbba8303eccff1f183e5a112c32780ad42867cf17a170fbd54935e3335caa`). Ele difere do ZIP da Release em bytes porque é o zipball do GitHub, mas o conteúdo é o mesmo.

  Nenhum teste, script, arquivo de CI ou temporário foi distribuído.
- **Smoke a partir do `vendor`, com dados sintéticos e SQLite:** 8 verificações, aprovadas com o autoload padrão, com o classmap autoritativo, em PHP 8.5 e 8.1, e de novo com as integrações opcionais instaladas.
  1. Inicialização e job único.
  2. Drenagem de várias filas em ordem de prioridade.
  3. Despacho pelo `Dispatcher` do Queues, com retry e dead letter.
  4. Renovação cooperativa do lease, sem perda de posse.
  5. Parada graciosa sem nova reserva.
  6. Processamento posterior da mensagem deixada pela parada.
  7. Nome de fila hostil recusado.
  8. Dependências mínimas.
- **Integrações opcionais:** `console`, `multitenant`, `logging`, `events`, `psr/log` e `psr/event-dispatcher`, instaladas do Packagist, com o audit limpo.
  - O `examples/demo.php` instalado roda.
  - O `examples/console.php` instalado lista os comandos `workers:run`, `once`, `drain`, `supervise`, `stop` e `status`.
  - `workers:run --queue='x;rm -rf /'` termina com exit 64.
- **Suíte auditada da tag contra o pacote instalado:** 144 testes e 656 asserções, todos aprovados.
  - Rodou com o autoload padrão e com o autoritativo, em PHP 8.5 e 8.1.
  - A suíte copia `tests/` da tag para o consumidor e carrega o código só do `vendor`.
  - Ela cobre resultado incerto, falha de conexão e reconexão controlada, supervisão, reinício, morte de worker, lock herdado, isolamento de tenant e de escopo do Core, argumentos hostis e comandos do console.

## 7. Regressão distribuída na CI

Workflow `.github/workflows/published.yml`. Ele faz checkout da tag `v0.1.0`, usada só para os testes e as configurações, e instala `gouveatech/workers:0.1.0` do Packagist num consumidor limpo. Em seguida confere três coisas: a versão, as referências (`3f75a78`) e que `vendor/gouveatech/workers` é idêntico ao `git archive` da tag. Por fim roda a suíte da tag com `--fail-on-skipped`. Não há cenário reimplementado.

| Run | Jobs | Escopo |
|---|---|---|
| 51455345601 | **11/11** | Unit e processos reais em PHP 8.1–8.5 × Ubuntu e Windows, com o autoload padrão e com o autoritativo; MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais com a suíte de integração |

## 8. CI e qualidade

| Run | Commit | Resultado |
|---|---|---|
| 51453417721 | `3f75a78` (tag) | Workers CI 14/14 |
| 51453989307 | `9d6b674` (workflow de release) | Workers CI 14/14 |
| 51454337933 | `9d6b674` | Stable release: publicou a v0.1.0 |
| 51455345519 | `ffe94c8` (workflow de regressão publicada) | Workers CI 14/14 |
| 51455345601 | `ffe94c8` | Regressão publicada 11/11 |
| 51455814913 | `ffe94c8` | Stable release: Release existente mantida |

A Workers CI cobre:

- PHPStan no nível máximo sem baseline;
- lint integral;
- `composer validate --strict` e `composer audit` online;
- PHPUnit com processos reais em PHP 8.1–8.5 × Ubuntu e Windows;
- serviços reais;
- consumidor limpo;
- Code Audit e git-meta.

Localmente, `gtaudit.py scan --changed` e `git-meta` deram 0 achados em todos os commits.

## 9. Commits desta missão

- `3f75a78` docs(release): prepare workers v0.1.0 (alvo da tag)
- `9d6b674` ci(release): publish v0.1.0 after CI with the repository token
- `ffe94c8` ci(published): run the v0.1.0 suite against the Packagist package
- este relatório (`docs(mission)`)
- no ADM, a seção 25 do catálogo (`docs/inventario/CATALOGO-APLICATIVOS-GOUVEATECH.md`)

## 10. Limitações

- **Garantias do Workers:**
  - A entrega é at-least-once, sem exactly-once; os handlers precisam tolerar repetição.
  - Os limites são cooperativos e checados entre jobs.
  - O Windows não tem SIGTERM; a parada passa pelo diretório de controle.
  - Os retries internos do phpredis ficam fora da garantia (recomendação: `Redis::OPT_MAX_RETRIES = 0`).
- **Ambiente de prova:** MySQL, PostgreSQL e Redis foram provados só na CI; aqui há apenas MariaDB 10.4. Redis Cluster não foi testado.
- **Contagem de asserções na CI:** o log dos jobs verdes não abre sem login. Os números de testes e asserções vêm da execução local da mesma montagem; a CI confirma apenas que todos os jobs passaram.
- **Packagist:** não há hook de atualização automática (seção 5).
- **Observação fora do escopo:** o `CHANGELOG.md` do Queues 0.1.0 (missão 041) tem uma frase contraditória, que diz que nenhuma tag foi criada logo depois de dizer que a versão foi publicada. Não foi corrigido aqui, porque está fora do escopo desta missão.
- **Permissões NTFS:** não verifiquei o proprietário NTFS dos arquivos criados e não vi nenhuma anomalia de permissão.

## 11. Pendências reais

- Configurar o hook GitHub→Packagist (ação do proprietário).
