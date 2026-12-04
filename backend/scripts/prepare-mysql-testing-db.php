<?php

/**
 * Prepara um banco MySQL EXCLUSIVO para a suíte de testes (PR 2.1).
 *
 * Uso (a partir de backend/):
 *   php scripts/prepare-mysql-testing-db.php            # cria `sae_testing` se não existir
 *   TEST_DB_NAME=outro_testing php scripts/prepare-mysql-testing-db.php
 *
 * Depois:
 *   DB_CONNECTION=mysql DB_DATABASE=sae_testing php vendor/bin/phpunit
 *
 * Segurança:
 *  - usa host/porta/usuário/senha do .env, sem exibi-los;
 *  - conecta SEM selecionar banco e executa apenas CREATE DATABASE IF NOT EXISTS;
 *  - recusa nomes que não terminem em _test/_testing ou iguais ao banco configurado no .env;
 *  - não apaga nada. O migrate:fresh dos testes roda somente no banco de testes
 *    (a trava em tests/TestCase.php confere o nome novamente).
 */

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$target = getenv('TEST_DB_NAME') ?: 'sae_testing';
$config = config('database.connections.mysql');

if (! preg_match('/^[A-Za-z0-9_]+_(test|testing)$/', $target)) {
    fwrite(STDERR, "Recusado: o nome do banco de testes deve terminar em _test ou _testing.\n");
    exit(1);
}
if (strcasecmp($target, (string) $config['database']) === 0) {
    fwrite(STDERR, "Recusado: o banco de testes não pode ser o mesmo banco configurado no .env.\n");
    exit(1);
}

try {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $config['host'], $config['port']);
    $pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $target));
    $tables = (int) $pdo->query(sprintf(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s", $pdo->quote($target)
    ))->fetchColumn();
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();
} catch (PDOException $e) {
    // Mensagem sem credenciais: apenas o código/estado do erro.
    fwrite(STDERR, 'Falha ao preparar o banco de testes (SQLSTATE '.$e->getCode()."). Verifique permissões do usuário MySQL.\n");
    exit(2);
}

echo "Banco de testes pronto: {$target} (MySQL {$version}; tabelas existentes: {$tables}).\n";
