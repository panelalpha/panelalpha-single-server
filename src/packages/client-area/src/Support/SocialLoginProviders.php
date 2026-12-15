<?php

namespace PanelAlpha\ClientArea\Support;

/**
 * The social login slugs the Client Area can use. The host and a paid package
 * both read this one list, so the Admin Area list and the Client Area cannot
 * drift apart.
 */
final class SocialLoginProviders
{
    /** @var list<string> */
    public const array SUPPORTED = ['google', 'facebook', 'github', 'linkedin'];
}
