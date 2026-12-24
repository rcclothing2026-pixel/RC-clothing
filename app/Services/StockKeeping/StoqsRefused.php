<?php

namespace App\Services\StockKeeping;

/** StoqS answered, and the answer is no: sending the same thing again cannot change it. */
class StoqsRefused extends \RuntimeException {}
