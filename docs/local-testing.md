# Local testing

**Status:** the local Ubuntu machines below were used to test every phase. Sites on them use `.test` domains; open them with `curl --resolve <domain>:80:<machine ip> http://<domain>/` or add the domain to `/etc/hosts`.

## Running the panel on a Mac

The queue runs on Redis, so the panel needs a Redis of its own. Not the default port: OrbStack forwards the test machines' ports to the Mac, so `127.0.0.1:6379` is the test machine's Redis, which requires a site login once a site there has Redis. Run the panel's on 6380 (once per machine):

```
brew install redis
redis-server --port 6380 --daemonize yes
```

and set `REDIS_PORT=6380` in the panel's `.env`.

Then one command starts everything the panel needs:

```
composer run dev
```

It runs the web server, the queue worker (Horizon, in `horizon:listen` mode so it restarts when code changes) and the frontend build together. The panel is then at `http://localhost:8000`, and the queue dashboard at `http://localhost:8000/horizon` for admins.

The queue worker matters: without it, clicking **Connect server** or **Deploy** records the request but nothing runs. When Redis is not running, those clicks fail with a connection error instead.

## What can be tested locally

| Feature                                       | Local?        | Needs                                      |
| --------------------------------------------- | ------------- | ------------------------------------------ |
| Connecting and provisioning a server          | Yes           | A local Ubuntu machine, or any real server |
| Creating sites and databases                  | Yes           | Same                                       |
| Creating the GitHub App, listing repositories | Yes           | Nothing extra                              |
| Deploy button, rollback                       | Yes           | Nothing extra                              |
| Deploy on push                                | With a tunnel | A temporary public address for the panel   |
| SSL certificates                              | No            | A real server and a real domain            |

## A local Ubuntu server

OrbStack is installed on this Mac and runs a full Ubuntu machine with systemd that behaves like a small VPS. A machine called `panel-test` exists.

Setup, as used for phase 1:

```
ssh-keygen -t ed25519 -N "" -f ~/.ssh/panel-test
orb create ubuntu:noble panel-test
orb -m panel-test -u root bash -c 'apt-get update && apt-get install -y openssh-server && systemctl enable --now ssh && hostname -I'
orb -m panel-test -u root bash -c "mkdir -p /root/.ssh && echo '$(cat ~/.ssh/panel-test.pub)' >> /root/.ssh/authorized_keys"

php artisan panel:server:import panel-test <ip from hostname -I> --key=$HOME/.ssh/panel-test
php artisan panel:diagnose 1
```

Then open the link it prints. With `composer run dev` running, the task finishes within a second.

`orb delete panel-test` and the steps above give a fresh server in about a minute, which is what makes it useful for testing provisioning again and again.

A plain Docker container is not a good substitute: it has no systemd, so services such as Nginx and MySQL do not start the way they do on a real server.

## Testing deploy on push

GitHub has to reach the panel, so the panel needs a public address while testing:

1. Start a tunnel (cloudflared or ngrok) pointing at `localhost:8000`.
2. Put the tunnel's address in the panel's **Public URL** setting. The panel updates the GitHub App's webhook address.
3. Push to a test repository and watch the deployment start.

The address changes each time a free tunnel restarts, so step 2 is repeated per session.

## Automated tests

- **Panel logic** (validation, type detection, webhook signature checks, script rendering) is covered by Pest tests that run without any server.
- **Server scripts** are tested by running them against the local Ubuntu machine. They are the part most likely to break, and only a real system can show that.

## Final check before real use

One full pass on a cheap real VPS with a real domain: connect, create a site of each type, issue SSL, push a change, roll back. SSL and DNS behaviour cannot be confirmed any other way.
