<?php

use Goldnead\Tickets\Tests\ConcurrencyTestCase;
use Goldnead\Tickets\Tests\TestCase;

uses(TestCase::class)->in('Feature');
uses(ConcurrencyTestCase::class)->in('Concurrency');
