# GitHub integration

**Status: design only, not built.** The GitHub API details below are from memory and will be checked against GitHub's documentation when this phase is built.

## Why a GitHub App

The panel connects through one private GitHub App that we own.

- Access is per repository. We choose which repositories the App can see.
- It needs only read access to code. It cannot push.
- Clone tokens last one hour and are created on demand, so there is no long-lived token to leak or rotate.
- One webhook covers every repository. Nothing has to be added per repository.

## Setup: one click in the panel

GitHub can create an App from a description sent by another site (the "app manifest" flow). The panel uses this so nobody has to fill in GitHub's App form by hand.

1. **Settings → GitHub → Create GitHub App.** The user chooses a personal account or an organisation.
2. The panel sends the browser to GitHub with the App's description: name, permissions, webhook address and return address.
3. The user confirms on GitHub with one click.
4. GitHub sends the browser back with a one-time code. The panel exchanges it for the App's id, private key and webhook secret, and stores them encrypted.
5. The panel sends the user on to **install** the App and choose which repositories it may access.
6. GitHub returns the user to the panel, which records the installation.

Repositories can be added or removed later from the App's page on GitHub. The panel has a **Sync** button and also updates itself from GitHub's installation webhooks.

### Permissions requested

| Permission | Level | Used for                                                                      |
| ---------- | ----- | ----------------------------------------------------------------------------- |
| Contents   | Read  | Cloning, and reading `composer.json` / `package.json` to detect the site type |
| Metadata   | Read  | Listing repositories and branches                                             |

| Event        | Used for                                                        |
| ------------ | --------------------------------------------------------------- |
| Push         | Deploy on push                                                  |
| Installation | Keeping the list of installed accounts and repositories current |

## How the panel uses the App

| Need                           | How                                                                                                                                                                                                   |
| ------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Prove it is the App            | Signs a short-lived token with the App's private key                                                                                                                                                  |
| List repositories and branches | Asks GitHub for the repositories of each installation                                                                                                                                                 |
| Detect the site type           | Reads the root file list and manifest files of the chosen repository                                                                                                                                  |
| Clone or fetch during a deploy | Requests a one-hour installation token and passes it to Git for that single command. The token is not written to the repository's configuration on the server and is gone when the deploy script ends |

## Deploy on push

1. Someone pushes to GitHub.
2. GitHub posts to `https://<panel>/webhooks/github`.
3. The panel checks the signature against the webhook secret and rejects the request when it does not match.
4. It finds every site where the repository and branch match and **Deploy on push** is on.
5. It queues a deployment for each and answers GitHub immediately. The deploy itself runs in the background.

Pushes that delete a branch, and pushes to other branches, are ignored.

## The panel must be reachable by GitHub

Creating the App, listing repositories and deploying by button all work when the panel runs on `localhost`, because the panel is the one calling GitHub.

Deploy on push is different: GitHub calls the panel, so the panel needs a public address.

- The panel has a **Public URL** setting. It is used for the webhook address.
- When the Public URL changes, the panel updates the App's webhook address at GitHub itself.
- While the panel has no public address, the site page shows deploy on push as unavailable. The **Deploy** button still works.
- For local testing, a tunnel provides a temporary public address. See [local-testing.md](local-testing.md).

## Not included

- GitLab, Bitbucket or plain Git URLs
- Writing back to GitHub (commit statuses, deployment records)
- More than one GitHub App
