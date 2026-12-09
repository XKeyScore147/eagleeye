<?php

namespace App\Services\Payments\Roxmint;

/** Roxmint's answer is unknown or temporary: keep the recharge pending and try again later with the same key. */
class RoxmintUncertain extends \RuntimeException {}
