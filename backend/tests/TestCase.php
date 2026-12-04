<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Roda depois de criar a aplicação e ANTES dos traits (RefreshDatabase executa
     * migrate:fresh aqui). Impede que a suíte apague ou altere um banco que não seja
     * exclusivo de testes — vale também para testes que não usam RefreshDatabase.
     *
     * Obs.: não usar o hook beforeRefreshingDatabase(): o trait RefreshDatabase
     * declara o mesmo método e ele sobrepõe o desta classe base.
     */
    protected function setUpTraits()
    {
        $this->assertSafeTestingDatabase();

        return parent::setUpTraits();
    }

    /**
     * Bancos permitidos:
     *  - SQLite em memória (padrão do phpunit.xml);
     *  - qualquer driver cujo nome de banco termine em `_test` ou `_testing`
     *    (ex.: MySQL dedicado `sae_testing`, criado manualmente e vazio).
     */
    protected function assertSafeTestingDatabase(): void
    {
        if (! $this->app->environment('testing')) {
            throw new RuntimeException('Testes só podem rodar com APP_ENV=testing.');
        }

        if ($this->app->configurationIsCached()) {
            throw new RuntimeException(
                'Configuração em cache (bootstrap/cache/config.php) ignora o phpunit.xml. '
                .'Remova o cache antes de rodar os testes.'
            );
        }

        $connection = config('database.default');
        $driver = config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");

        $inMemorySqlite = $driver === 'sqlite' && $database === ':memory:';
        $dedicatedTestDb = (bool) preg_match('/_(test|testing)$/', $database);

        if (! $inMemorySqlite && ! $dedicatedTestDb) {
            throw new RuntimeException(sprintf(
                'Banco de testes recusado (conexão "%s", driver "%s"). Use SQLite em memória '
                .'ou um banco dedicado cujo nome termine em _test/_testing.',
                $connection,
                $driver,
            ));
        }

        // Defesa extra: a conexão efetivamente aberta deve ser a mesma configurada.
        if ($inMemorySqlite && DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Conexão aberta diverge da configuração de testes.');
        }
    }
}
