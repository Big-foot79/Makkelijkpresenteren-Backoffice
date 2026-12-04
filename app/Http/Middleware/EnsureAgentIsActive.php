<?php

namespace App\Http\Middleware;

use App\Models\OAuthUser;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may use the MCP server: an active AI-agent user (Sanctum token from `backoffice:agent`), or an active
 * administrator who connected Claude with OAuth. Switching a user off in the panel (Gebruikers → actief)
 * cuts off all their tokens at once.
 */
class EnsureAgentIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $allowed = ($user instanceof User && $user->is_active && $user->isAgent())
            || ($user instanceof OAuthUser && $user->is_active && $user->isAdmin());

        if (! $allowed) {
            abort(403, 'Alleen actieve AI-agents en beheerders (via de Claude-connector) hebben toegang tot de MCP-server.');
        }

        return $next($request);
    }
}
