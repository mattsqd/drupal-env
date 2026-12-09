<?php

namespace DrupalEnv\Robo\Plugin\Commands;

use DrupalEnv\Environment\DbDump;
use DrupalEnv\Robo\DenvTrait;
use Robo\ResultData;
use Robo\Tasks;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Database backup commands that act on the local environment.
 *
 * @class RoboFile
 */
class DenvDbCommands extends Tasks
{
    use DenvTrait;

    /**
     * Back up the local database under an id.
     *
     * @command denv:db-backup
     *
     * @param string $id Letters, numbers, dots, dashes and underscores.
     *
     * @option env The local environment to use.
     * @option dir The directory to write to, instead of a temporary one.
     *
     * @return \Robo\ResultData
     */
    public function dbBackup(SymfonyStyle $io, string $id, array $opts = ['dir' => '', 'env' => null]): ResultData
    {
        return $this->runDb($io, 'dbBackup', $id, $opts);
    }

    /**
     * Restore the local database from a backup id.
     *
     * @command denv:db-restore
     *
     * @param string $id The id used when backing up.
     *
     * @option env The local environment to use.
     * @option dir The directory the backup is in, instead of the temporary one.
     *
     * @return \Robo\ResultData
     */
    public function dbRestore(SymfonyStyle $io, string $id, array $opts = ['dir' => '', 'env' => null]): ResultData
    {
        return $this->runDb($io, 'dbRestore', $id, $opts);
    }

    /**
     * Delete a database backup id.
     *
     * @command denv:db-delete
     *
     * @param string $id The id used when backing up.
     *
     * @option env The local environment to use.
     * @option dir The directory the backup is in, instead of the temporary one.
     *
     * @return \Robo\ResultData
     */
    public function dbDelete(SymfonyStyle $io, string $id, array $opts = ['dir' => '', 'env' => null]): ResultData
    {
        return $this->runDb($io, 'dbDelete', $id, $opts);
    }

    /**
     * Validate the id and call the environment method.
     */
    protected function runDb(SymfonyStyle $io, string $method, string $id, array $opts): ResultData
    {
        try {
            DbDump::validateId($id);
            $this->localEnv()->$method($io, $id, (string) ($opts['dir'] ?? ''));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());
            return new ResultData(1, $e->getMessage());
        }
        return new ResultData(0);
    }
}
