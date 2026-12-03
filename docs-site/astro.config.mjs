// @ts-check
import starlight from '@astrojs/starlight';
import { defineConfig } from 'astro/config';

// Set DOCS_SITE_URL to the address the docs are served from, such as
// https://docs.example.com, so links in search results and social cards are absolute.
export default defineConfig({
    site: process.env.DOCS_SITE_URL ?? 'http://localhost:4321',
    integrations: [
        starlight({
            title: 'Cloud Panel Docs',
            description:
                'How to connect servers, create sites, deploy from GitHub and keep everything healthy with Cloud Panel.',
            logo: { src: './src/assets/logo.svg', alt: 'Cloud Panel' },
            favicon: '/favicon.svg',
            customCss: ['./src/styles/theme.css'],
            lastUpdated: true,
            tableOfContents: { minHeadingLevel: 2, maxHeadingLevel: 3 },
            expressiveCode: {
                themes: ['github-dark-default', 'github-light-default'],
                styleOverrides: { borderRadius: '0.7rem' },
            },
            head: [
                {
                    tag: 'link',
                    attrs: { rel: 'preconnect', href: 'https://fonts.bunny.net' },
                },
                {
                    tag: 'link',
                    attrs: {
                        rel: 'stylesheet',
                        href: 'https://fonts.bunny.net/css?family=urbanist:400,500,600,700&display=swap',
                    },
                },
            ],
            sidebar: [
                {
                    label: 'Getting started',
                    items: [
                        { label: 'Introduction', slug: 'getting-started/introduction' },
                        { label: 'Quick start', slug: 'getting-started/quick-start' },
                        { label: 'Key ideas', slug: 'getting-started/concepts' },
                    ],
                },
                {
                    label: 'Servers',
                    items: [
                        { label: 'Connect a server', slug: 'servers/connect' },
                        { label: 'The server page', slug: 'servers/server-page' },
                        { label: 'Updates', slug: 'servers/updates' },
                        { label: 'Disk space', slug: 'servers/storage' },
                        { label: 'Restart, remove and wipe', slug: 'servers/restart-remove-wipe' },
                    ],
                },
                {
                    label: 'Sites',
                    items: [
                        { label: 'Create a site', slug: 'sites/create' },
                        { label: 'Site types', slug: 'sites/types' },
                        { label: 'WordPress', slug: 'sites/wordpress' },
                        { label: 'Domains and SSL', slug: 'sites/domains-ssl' },
                        { label: 'Environment, commands and logs', slug: 'sites/environment-commands-logs' },
                        { label: 'Delete a site', slug: 'sites/delete' },
                    ],
                },
                {
                    label: 'Deployments',
                    items: [
                        { label: 'How a deploy works', slug: 'deployments/how-it-works' },
                        { label: 'Deploy on push', slug: 'deployments/deploy-on-push' },
                        { label: 'Deploy hook for CI', slug: 'deployments/deploy-hook' },
                        { label: 'Retry and roll back', slug: 'deployments/retry-rollback' },
                        { label: 'Deploy scripts', slug: 'deployments/deploy-scripts' },
                    ],
                },
                {
                    label: 'Databases',
                    items: [
                        { label: 'MySQL and PostgreSQL', slug: 'databases/overview' },
                        { label: 'Redis', slug: 'databases/redis' },
                        { label: 'Browse data and run SQL', slug: 'databases/browse' },
                    ],
                },
                {
                    label: 'Keep it healthy',
                    items: [
                        { label: 'Monitoring and alerts', slug: 'operations/monitoring' },
                        { label: 'Backups', slug: 'operations/backups' },
                        { label: 'Notifications', slug: 'operations/notifications' },
                    ],
                },
                {
                    label: 'Team and settings',
                    items: [
                        { label: 'Team and roles', slug: 'settings/team' },
                        { label: 'GitHub App', slug: 'settings/github' },
                    ],
                },
                {
                    label: 'Help',
                    items: [
                        { label: 'Troubleshooting', slug: 'help/troubleshooting' },
                        { label: 'Running the panel', slug: 'help/running-the-panel' },
                    ],
                },
            ],
        }),
    ],
});
