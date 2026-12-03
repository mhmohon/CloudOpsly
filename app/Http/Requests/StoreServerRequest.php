<?php

namespace App\Http\Requests;

use App\Servers\Provisioner;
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
                Rule::unique('servers')->where('ssh_port', (int) $this->input('ssh_port')),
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
            'ip_address.unique' => 'This server is already connected.',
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
