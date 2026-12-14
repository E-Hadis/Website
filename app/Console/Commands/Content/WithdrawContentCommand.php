<?php

declare(strict_types=1);

namespace App\Console\Commands\Content;

use App\Services\Content\WithdrawalService;
use Illuminate\Console\Command;
use Throwable;

class WithdrawContentCommand extends Command
{
    protected $signature = 'ehadis:content:withdraw
        {type : Entity type (hadith, work, person, topic, media_asset)}
        {id : Entity numeric ID}
        {--reason=editorial_withdrawal : Audit reason for withdrawal}';

    protected $description = 'Withdraw published content immediately with tombstone, audit record, and CDN purge';

    public function __construct(
        private readonly WithdrawalService $withdrawal,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        try {
            $res = $this->withdrawal->withdraw(
                entityType: (string) $this->argument('type'),
                entityId: (int) $this->argument('id'),
                reason: (string) ($this->option('reason') ?? 'editorial_withdrawal'),
            );
        } catch (Throwable $e) {
            $this->error('Withdrawal failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
