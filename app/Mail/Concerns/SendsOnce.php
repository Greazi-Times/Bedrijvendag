<?php

namespace App\Mail\Concerns;

use Illuminate\Support\Facades\Cache;
use Throwable;

/** A queue retry never delivers the same security notice twice: the key is only released when sending failed. */
trait SendsOnce
{
    public function send($mailer)
    {
        $key = 'auth-sec:mail:'.$this->onceKey;

        if (! Cache::add($key, 1, now()->addDay())) {
            return null;
        }

        try {
            return parent::send($mailer);
        } catch (Throwable $e) {
            Cache::forget($key);

            throw $e;
        }
    }
}
