<?php

declare(strict_types=1);

namespace WebsiteManager\Config;

use RuntimeException;

/**
 * Erreur de configuration. Le message est destiné aux journaux et au CLI,
 * jamais à une réponse HTTP détaillée.
 */
final class ConfigurationException extends RuntimeException
{
}
