# AI agents

**Status: built.** Tested with the panel's test suite and in the browser. Not yet run against a real server (see the end).

An owner or admin can install an AI agent on a server with one click and an API key, then talk to it from the server page. The panel offers three:

| Agent       | npm package                 | Keys it takes     | What it is                                                                              |
| ----------- | --------------------------- | ----------------- | --------------------------------------------------------------------------------------- |
| OpenClaw    | `openclaw`                  | Anthropic, OpenAI | An open-source personal assistant. Runs all the time as a gateway with its own web chat |
| Claude Code | `@anthropic-ai/claude-code` | Anthropic         | Anthropic's coding agent                                                                |
| Codex CLI   | `@openai/codex`             | OpenAI            | OpenAI's coding agent                                                                   |

Gemini CLI was left out: its README now says it is for Enterprise Code Assist customers only. Hermes Agent (Nous Research) could be added the same way once its non-interactive setup is confirmed.

## Using it

Server page → **AI agents** tab. The tab is shown to owners and admins only.

1. **Install** on an agent's card. Choose the provider when it takes more than one, paste the API key, and tick **Let it run commands as root** only if it should have sudo. The install runs as a task, like a PHP install.
2. Once the card says **Ready**, **Chat** opens the chat under the cards. Enter sends, Shift+Enter adds a line. The agent answers one message at a time.
3. The agent remembers the conversation until **New conversation**. Each message is a task named "Ask <agent>", so the whole exchange is also in the server's **Activity**, with who sent it.
4. **Remove** deletes the agent's user with everything in its home folder.

OpenClaw also has its own web chat. The chat panel shows an SSH tunnel command for your own SSH login, the address to open (`http://localhost:18789`) and a **Show gateway secret** button for the secret the web chat asks for.

## On the server

```
/opt/panel/agents/node/24/        Node.js for the agents only, apart from the sites' versions
/opt/panel/agents/npm/bin/        openclaw, claude, codex
/home/agent-<name>/               one Linux user per agent: agent-openclaw, agent-claude, agent-codex
├── .panel/agent.env              the API key (mode 600, only that user can read it)
└── workspace/                    where the agent works (a git repository for Codex)
/etc/sudoers.d/agent-<name>       only when sudo was ticked
/etc/systemd/system/openclaw-gateway.service   OpenClaw only: runs as agent-openclaw, listens on 127.0.0.1:18789
```

How each agent is called for one message:

| Agent       | First message of a conversation                                             | Later messages                                              |
| ----------- | --------------------------------------------------------------------------- | ----------------------------------------------------------- |
| OpenClaw    | `openclaw agent --agent main --message "…"` (OpenClaw keeps its own memory) | the same                                                    |
| Claude Code | `claude --bare -p "…" --permission-mode bypassPermissions`                  | adds `--continue`                                           |
| Codex CLI   | `codex exec --skip-git-repo-check --sandbox danger-full-access "…"`         | `codex exec --sandbox danger-full-access resume --last "…"` |

The agents run without asking for approval because no one is there to approve. The boundary is the Linux user: without sudo an agent can change only its own home folder, and it can read what any unprivileged user can.

## Security

| Risk                                  | Control                                                                                                                   |
| ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| An agent is told to do harm           | Only owners and admins can install agents or send messages. Every message is recorded as a task with the sender           |
| An agent damages the server or a site | Each agent is its own unprivileged user; sites' home folders are not readable by it. Sudo is opt-in and shown on the card |
| The API key leaks                     | Encrypted in the panel database; on the server only the agent's user can read it. It is never sent back to the browser    |
| The OpenClaw web chat is exposed      | The gateway listens on the loopback address only and needs its secret. It is reached through an SSH tunnel                |
| Shell injection through a message     | The message goes into the script as one shell-quoted word, and to the agent as one argument                               |

Removing an agent stops its service and deletes its user. Removing the last agent also deletes `/opt/panel/agents`.

## Not yet confirmed

The flags come from each project's documentation (checked 2026-12-04). OpenClaw changes almost daily, so these need one run on a real Ubuntu server:

| Item                                                                                       | Why it could not be checked locally                                                                          |
| ------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------ |
| `openclaw onboard --non-interactive` with these flags, including `--gateway-token-ref-env` | Needs a real install and key. If a flag was renamed, the task log shows it                                   |
| OpenClaw with an OpenAI key (`--auth-choice openai-api-key --secret-input-mode ref`)       | The docs show this form; it was not run                                                                      |
| `codex exec … resume --last` with a new prompt                                             | The docs show the form; flag placement with `resume` is only partly documented                               |
| `claude --bare -p` continuing with `--continue`                                            | What happens when there is no earlier conversation is not documented; the panel only adds it after an answer |
| npm's `--allow-scripts` on the npm that ships with Node.js 24                              | Older npm versions ignore it; newer ones need it for packages with install scripts                           |
