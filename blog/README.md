# DevNotes static blog (Hugo + GitHub Pages)

Posts are Markdown files in `content/posts/`. Pushing to `main` builds and publishes the site.

## One-time setup
1. Repo **Settings > Pages > Build and deployment > Source**: choose **GitHub Actions**.
2. Push to `main`. The site appears at https://littlebear-bb.github.io/blogpost/.

## Write a post
```bash
cd blog
hugo new posts/my-post.md   # then set draft: false
```
Or create the file by hand under `content/posts/`.

## Comments (Giscus)
1. Enable **Discussions** in the repo settings and install the [giscus app](https://github.com/apps/giscus).
2. Get the values at https://giscus.app and fill in `[params.giscus]` in `hugo.toml` (`repo`, `repoId`, `categoryId`).

## Local preview
Install [Hugo](https://gohugo.io/installation/) (0.147 or newer), then `cd blog && hugo server`. Search only works on the built site (`hugo && npx pagefind --site public`). Mermaid diagrams need `static/js/mermaid.min.js` locally; CI downloads it at build time (`curl -fsSL https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.min.js -o static/js/mermaid.min.js`, the file is git-ignored).

## Diagrams
Write diagrams as ```` ```mermaid ```` code blocks. Prefer `flowchart TD` (top-down) so diagrams stay readable on phones.
