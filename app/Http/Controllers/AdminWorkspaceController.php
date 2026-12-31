<?php

namespace App\Http\Controllers;

use App\Domain\Auth\AuthenticatedSubject;
use App\Domain\Provisioning\WorkspaceDeletion;
use App\Domain\Vault\Exceptions\PathTraversalRejected;
use App\Domain\Vault\VaultRootGuard;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class AdminWorkspaceController extends Controller
{
    public function __construct(
        private readonly VaultRootGuard $rootGuard = new VaultRootGuard,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'slug' => ['required', 'string', 'max:191'],
            'name' => ['required', 'string', 'max:191'],
            'vault_path' => ['required', 'string', 'max:700'],
        ]);

        try {
            $canonicalVault = $this->rootGuard->validate($validated['vault_path']);
        } catch (PathTraversalRejected $exception) {
            throw ValidationException::withMessages(['vault_path' => [$exception->getMessage()]]);
        }

        // Create vault directory if absent
        if (! is_dir($canonicalVault)) {
            @mkdir($canonicalVault, 0755, true);
        }

        $workspace = Workspace::create([
            'tenant_id' => $validated['tenant_id'],
            'slug' => $validated['slug'],
            'name' => $validated['name'],
            'vault_path' => $canonicalVault,
        ]);

        return response()->json([
            'data' => [
                'id' => $workspace->id,
                'tenant_id' => $workspace->tenant_id,
                'slug' => $workspace->slug,
                'name' => $workspace->name,
                'vault_path' => $workspace->vault_path,
            ],
        ], 201);
    }

    public function update(Request $request, Workspace $workspace): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:191'],
            'slug' => ['sometimes', 'string', 'max:191'],
            'vault_path' => ['sometimes', 'string', 'max:700'],
            // Storage quota (#390): null = instance default, 0 = unlimited.
            'storage_quota_mb' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10485760'],
        ]);

        if (isset($validated['vault_path'])) {
            try {
                $validated['vault_path'] = $this->rootGuard->validate($validated['vault_path'], $workspace->id);
            } catch (PathTraversalRejected $exception) {
                throw ValidationException::withMessages(['vault_path' => [$exception->getMessage()]]);
            }
        }

        $workspace->update($validated);

        return response()->json([
            'data' => [
                'id' => $workspace->id,
                'tenant_id' => $workspace->tenant_id,
                'slug' => $workspace->slug,
                'name' => $workspace->name,
                'vault_path' => $workspace->vault_path,
                'storage' => app(\App\Domain\Quota\WorkspaceQuota::class)->status($workspace) + ['quota_mb' => $workspace->storage_quota_mb],
            ],
        ]);
    }

    /**
     * What deleting the workspace would remove (Administration › Workspaces):
     * notes, local folder, store, and the reason it is refused, if any.
     */
    public function deletionPlan(Request $request, Workspace $workspace, WorkspaceDeletion $deletion): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['data' => $deletion->plan($workspace, $request->boolean('with_store'))]);
    }

    /**
     * Deletes the workspace from Jotter (and with `with_store` its vault
     * store), never the files in the store. The caller types the slug back.
     */
    public function destroy(Request $request, Workspace $workspace, WorkspaceDeletion $deletion): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'confirm_slug' => ['required', 'string', 'max:191'],
            'with_store' => ['sometimes', 'boolean'],
        ]);
        if ($validated['confirm_slug'] !== (string) $workspace->slug) {
            throw ValidationException::withMessages(['confirm_slug' => [__('messages.workspace_delete_confirm_mismatch')]]);
        }

        try {
            $counts = $deletion->delete($workspace, (bool) ($validated['with_store'] ?? false), $this->currentSubject($request)?->subjectId);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['message' => __('messages.workspace_deleted'), 'data' => $counts]);
    }

    private function authorizeAdmin(Request $request): void
    {
        if (config('jotter.auth_bypass', false)) {
            return;
        }

        $subject = $this->currentSubject($request);
        if (! $subject || ! $subject->isAdmin) {
            abort(403, 'Administrator access required.');
        }
    }

    /**
     * AuthorizeWorkspaceAccess middleware resolves the caller via the app's own
     * IdentityProvider (not Laravel's built-in auth guard — $request->user() is never
     * populated by the GrandpaSSOn cookie-auth path, only by LocalIdentityProvider's
     * password-login flow) and stashes the result here.
     */
    private function currentSubject(Request $request): ?AuthenticatedSubject
    {
        return $request->attributes->get('authenticated_subject');
    }
}
