<?php

namespace App\Console\Commands;

use App\Invoicing\DocumentLock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('documents:lock')]
#[Description('Create the database triggers that keep issued documents from being changed or deleted')]
class LockDocuments extends Command
{
    public function handle(): int
    {
        DocumentLock::install();
        DocumentLock::hashFiles();
        $this->components->info('Issued documents, DATEV exports and the journal are locked in the database.');

        return self::SUCCESS;
    }
}
