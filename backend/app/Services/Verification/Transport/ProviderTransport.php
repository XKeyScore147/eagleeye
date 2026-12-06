<?php

namespace App\Services\Verification\Transport;

interface ProviderTransport
{
    /** @param array $request output of RequestBuilder::build() */
    public function send(array $request, array $allowedHosts): ProviderResponse;
}
