# Cloud Panel docs site

The public user guide for Cloud Panel, built with [Astro Starlight](https://starlight.astro.build). It is separate from the panel: it has its own `package.json` and builds to static HTML that any host can serve, such as `docs.example.com`.

The design notes for people working on the panel stay in [`../docs`](../docs).

## Run it

```bash
cd docs-site
npm install
npm run dev       # http://localhost:4321
npm run build     # writes dist/
npm run preview   # serves dist/
```

## Write a page

Pages are Markdown or MDX files in `src/content/docs/`. The file's path is its URL: `src/content/docs/sites/create.mdx` is `/sites/create/`. Add new pages to the sidebar in `astro.config.mjs`.

MDX pages can use Starlight's components: `Aside` (callouts), `Steps`, `Tabs`, `Card`, `LinkCard` and `FileTree`. See the existing pages for examples.

The look (lime on olive, Urbanist) is in `src/styles/theme.css`.

## Publish it

`npm run build` writes a static site to `dist/`. Set `DOCS_SITE_URL` to the address it will be served from, so links in search results are absolute:

```bash
DOCS_SITE_URL=https://docs.example.com npm run build
```

To host it with Cloud Panel itself, create a **Static** site from this repository with the web folder `docs-site/dist` and this deploy script:

```bash
cd docs-site && npm ci && npm run build
```
