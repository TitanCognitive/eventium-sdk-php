<?php

/**
 * Every gateway path this SDK calls, named once.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * ContractTest::testEveryPathIsPublished asserts each one is in the pinned
 * document, so a typo or an operation that was never published cannot reach
 * a release. ContractTest::testPathTableMatchesPythonSdk asserts this table
 * has not diverged from the Python SDK's.
 *
 * There is deliberately NO /projects entry: the published contract has no
 * projects collection. Addressable workspace, project and channel contexts
 * come back from /api/me/scopes.
 */

declare(strict_types=1);

namespace Eventium;

final class Paths
{
    /** @var array<string, string> */
    public const ALL = [
        'health' => '/api/health',
        'health_deps' => '/api/health/deps',
        'public_config' => '/api/public-config',
        'auth_session' => '/api/auth/session',
        'auth_logout' => '/api/auth/logout',
        'me_scopes' => '/api/me/scopes',
        'me_capabilities' => '/api/me/capabilities',
        'api_keys' => '/api/api-keys',
        'api_key_item' => '/api/api-keys/{key_id}',
        'chat_threads' => '/api/chat/threads',
        'chat_stream' => '/api/chat/stream',
        'webhook_events' => '/api/webhooks/events',
        'webhook_endpoints' => '/api/webhooks/endpoints',
        'webhook_endpoint_item' => '/api/webhooks/endpoints/{endpoint_id}',
        'webhook_deliveries' => '/api/webhooks/deliveries',
        'webhook_test' => '/api/webhooks/test',
        'mcp_tools' => '/api/mcp/tools',
        'mcp_tools_install' => '/api/mcp/tools/install',
        'mcp_tools_invoke' => '/api/mcp/tools/invoke',
        'skills' => '/api/skills',
        'skills_install' => '/api/skills/install',
        'marketplace_listings' => '/api/marketplace/listings',
        'marketplace_install' => '/api/marketplace/listings/{listing_id}/install',
        'documents_ingest' => '/api/documents/ingest',
        'media_uploads_init' => '/api/media/uploads/init',
        'workspace_agent_selection' => '/api/workspaces/{workspace_id}/agent-selection',
        'workspace_memory_selection' => '/api/workspaces/{workspace_id}/memory-selection',
        'dev_agent_models' => '/api/dev/agent/models',
        'dev_agent_turn' => '/api/dev/agent/turn',
        'developer_mcp_test_catalog' => '/api/developer/mcp-test/catalog',
    ];

    /**
     * The path registered under $name.
     *
     * Every call site is a literal in this package, so a miss is a
     * programming error here and not something a caller can cause.
     */
    public static function of(string $name): string
    {
        $path = self::ALL[$name] ?? null;
        if ($path === null) {
            throw new EventiumException(sprintf('Unknown path name "%s".', $name));
        }
        return $path;
    }

    /** Substitutes one {placeholder}, percent-encoding the value. */
    public static function fill(string $template, string $placeholder, string $value): string
    {
        return str_replace('{' . $placeholder . '}', self::percentEncode($value), $template);
    }

    /**
     * Percent-encodes a path segment.
     *
     * Everything outside RFC 3986's unreserved set is encoded, "/" included:
     * an identifier containing a slash must not be able to add a path
     * segment, which is how a crafted id reaches an endpoint the caller
     * never addressed. rawurlencode already does exactly this, but it is
     * worth saying why it and not urlencode, which encodes a space as "+".
     */
    public static function percentEncode(string $value): string
    {
        return rawurlencode($value);
    }
}
