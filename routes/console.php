<?php

declare(strict_types=1);

use App\Console\Commands\BackupApplication;
use App\Console\Commands\RestoreDrill;
use App\Console\Commands\VerifyIntegrity;
use App\Console\Commands\CheckSqlSafety;
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:run')->daily()->at('02:00')->onOneServer();
Schedule::command('integrity:verify')->daily()->at('03:00')->onOneServer();
Schedule::command('sql:safety')->weekly()->onOneServer();
Schedule::command('stock:reconcile')->daily()->at('04:00')->onOneServer();
