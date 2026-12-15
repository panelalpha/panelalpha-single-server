<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * What `license:use-key` learns about a key before the panel takes it.
 * Community and source builds ask nobody; a paid build asks the licence
 * server, so a key it holds no paid licence for changes nothing.
 */
interface LicenceKeyCheck
{
    /**
     * `refusal`: why the key must not be used; `warning`: what to say when it
     * is used anyway.
     *
     * @return array{refusal: string|null, warning: string|null}
     *
     * @throws \Throwable when the licence server cannot be asked
     */
    public function check(string $key): array;
}
