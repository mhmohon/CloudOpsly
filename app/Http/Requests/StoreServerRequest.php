<?php

namespace App\Http\Requests;

use App\Models\Server;
use App\Models\Workspace;
use App\Servers\Provisioner;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreServerRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'ssh_port' => $this->input('ssh_port') ?: 22,
            'ssh_user' => $this->input('ssh_user') ?: 'root',
            'password' => $this->input('password') ?: null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/'],
            'ip_address' => [
                'required', 'ip',
                // One server, one workspace: two would overwrite each other's Nginx, firewall,
                // SSH keys and site users. This is checked across every workspace.
                function (string $attribute, mixed $value, Closure $fail) {
                    $taken = Server::query()->withoutGlobalScope('workspace')
                        ->where('ip_address', $value)->where('ssh_port', (int) $this->input('ssh_port'))
                        ->first(['id', 'workspace_id']);

                    if ($taken !== null) {
                        $fail($taken->workspace_id === Workspace::currentId()
                            ? 'This server is already connected.'
                            : 'This server is already connected to another workspace on this panel. Ask its owner to invite you to their workspace instead.');
                    }
                },
            ],
            'password' => ['nullable', 'string', 'max:255'],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            'ssh_user' => ['required', 'string', 'regex:/^[a-z_][a-z0-9_-]{0,31}$/'],
            'php' => ['present', 'array'],
            'php.*' => ['string', Rule::in(Provisioner::PHP_VERSIONS)],
            'node' => ['present', 'array'],
            'node.*' => ['string', Rule::in(Provisioner::NODE_VERSIONS)],
            'mysql' => ['required', 'boolean'],
            'postgresql' => ['required', 'boolean'],
            'redis' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => 'Use letters, numbers, spaces, dots, dashes and underscores.',
            'ip_address.ip' => 'Enter the server\'s IP address, such as 203.0.113.10.',
            'ssh_user.regex' => 'That isn\'t a valid Linux user name.',
        ];
    }

    /**
     * @return array{php: list<string>, node: list<string>, mysql: bool, postgresql: bool, redis: bool}
     */
    public function softwareOptions(): array
    {
        return [
            'php' => array_values(array_intersect(Provisioner::PHP_VERSIONS, $this->array('php'))),
            'node' => Provisioner::nodeOption($this->array('node')),
            'mysql' => $this->boolean('mysql'),
            'postgresql' => $this->boolean('postgresql'),
            'redis' => $this->boolean('redis'),
        ];
    }
}
