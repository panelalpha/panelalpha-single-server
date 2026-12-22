<?php

return [
    /*
    | The panel's version. A release is tagged v<version>, and its image is
    | ghcr.io/panelalpha/single-server-community:v<version>, which the Engine
    | pulls instead of building the Dockerfile
    | (.panelalpha/overrides/docker-compose.override.yml; PanelalphaConfigTest
    | keeps the two in step).
    */
    'version' => '2.0.3',
];
