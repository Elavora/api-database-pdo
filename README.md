# elavora/api-database-pdo

[![Packagist Version](https://img.shields.io/packagist/v/elavora/api-database-pdo.svg?style=flat-square)](https://packagist.org/packages/elavora/api-database-pdo)
[![PHP Version](https://img.shields.io/packagist/php-v/elavora/api-database-pdo.svg?style=flat-square)](https://packagist.org/packages/elavora/api-database-pdo)
[![Qualidade](https://github.com/Elavora/api-database-pdo/actions/workflows/quality.yml/badge.svg?branch=main)](https://github.com/Elavora/api-database-pdo/actions/workflows/quality.yml)
[![CodeQL](https://github.com/Elavora/api-database-pdo/actions/workflows/codeql.yml/badge.svg?branch=main)](https://github.com/Elavora/api-database-pdo/actions/workflows/codeql.yml)
[![License](https://img.shields.io/packagist/l/elavora/api-database-pdo.svg?style=flat-square)](LICENSE)

Fábrica de conexões PDO e helper simples de consultas para o framework Elavora.
É a base de `api-database-mysql`, `api-database-postgresql` e `api-database-sqlite`.

- Versão: **1.0.0**. Dependentes devem exigir `"elavora/api-database-pdo": "^1.0"`.
- Exige `elavora/api-framework` `^4.1 || ^5.0 || ^6.0`, PHP `>=8.4` e `ext-pdo`.

Registre `PdoExtension` com `dsn`, `username`, `password` e `options`, ou use
`connections` para configurar várias conexões nomeadas.

Ao registrar a extensão, o container recebe `DatabaseConnectionFactory`, `PdoDatabase`
e `TransactionManager` (o mesmo `PdoDatabase`, usado pelo atributo `Transaction` do framework).
`PdoDatabase` tem os métodos `execute`, `fetch`, `fetchAll`, `value`, `select`, `insert`,
`update`, `delete` e `exists`.

Opcionalmente, `TransientRetry` repete uma operação que falhe por deadlock (SQLSTATE `40P01`) ou falha de
serialização (`40001`), só fora de transação aberta, com espera aleatória e orçamento de tempo; ao esgotar,
relança a exceção original. Veja a seção `TransientRetry` do guia de uso.

A especificação completa, com regras e exemplos, está em [docs/USO.md](docs/USO.md).

## Instalação

```bash
composer require elavora/api-database-pdo
```

Requisitos: PHP 8.4 ou superior, `ext-pdo` e `elavora/api-framework` `^4.1 || ^5.0 || ^6.0`.

## Desenvolvimento e testes

Você só precisa de Docker. O ambiente é a imagem `ghcr.io/elavora/php-dev:8.4-latest`: abra o repositório no VS Code
com **Dev Containers: Reopen in Container**, ou rode no PowerShell:

```powershell
docker run --rm --mount "type=bind,source=$($PWD.Path),target=/workspace" -w /workspace ghcr.io/elavora/php-dev:8.4-latest sh -lc 'git config --global --add safe.directory /workspace && composer install --no-interaction --prefer-dist && composer check'
```

Scripts do Composer:

```bash
composer check     # lint, testes e PHPStan
composer test      # testes PHPUnit
composer lint      # sintaxe (elavora-standards lint)
composer analyse   # PHPStan, nível 8
```

O código segue o padrão PER-CS, com as regras do pacote `elavora/code-standards`. No devcontainer, o arquivo é
formatado ao salvar; no PR, o CI formata o que faltou e commita a correção (`style: organiza o código`).
Os testes rodam no CI, no workflow **Qualidade**, em todo PR. O passo a passo, o que roda no CI e como reproduzi-lo
estão em [Desenvolvimento e testes](docs/DESENVOLVIMENTO.md).

## Como contribuir

1. Crie uma branch a partir da `main` (`feat/...`, `fix/...` ou `docs/...`).
2. Faça commits em português do Brasil, no padrão Conventional Commits (`feat: ...`, `fix: ...`, `docs: ...`).
3. Rode `composer check` antes de abrir o PR.
4. Abra o PR para a `main`, preencha o template e aplique as labels que definem a versão
   ([Versões e release](docs/AUTOMACAO.md#versões-e-release)).
5. Confira o comentário do pipeline de qualidade no PR. Ele não bloqueia o merge, mas quem revisa olha o resultado.

## Versões

Cada PR integrado na `main` gera uma versão automaticamente, conforme as labels do PR: sem a label `release` sai uma
beta (`1.1.0-beta.1`), com ela sai a estável (`1.1.0`). A `1.0.0` sai do PR de upgrade e adoção do pipeline
(`upgrade` mais `release`, a partir da `0.2.0`). As tags novas não têm o prefixo `v`, e as notas de cada
GitHub Release são geradas em português a partir dos PRs. Veja [Versões e release](docs/AUTOMACAO.md#versões-e-release).

## Documentação

1. [Guia de uso](docs/USO.md): a especificação do pacote, com a API pública e exemplos.
2. [Desenvolvimento e testes](docs/DESENVOLVIMENTO.md): ambiente, como rodar os testes e o que roda no CI.
3. [Automação do repositório](docs/AUTOMACAO.md): workflows, Dependabot, estilo de código, labels e versões.

## Licença

MIT
