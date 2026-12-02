---
title: "Hello, World: Starting a Tech Blog"
date: 2026-12-02T09:00:00+07:00
description: "First post: how this blog works and what to expect."
tags: ["meta", "git"]
categories: ["Notes"]
---

Welcome to my blog. Every post is a Markdown file in a Git repository, built into a static site and published with GitHub Pages.

## Writing a new post

Create a file under `blog/content/posts/` and push it to `main`:

```bash
cd blog
hugo new posts/my-first-post.md
# edit the file, set draft: false
git add . && git commit -m "Add new post" && git push
```

## A code sample

Hover over a code block to see the copy button:

```python
def greet(name: str) -> str:
    return f"Hello, {name}!"

print(greet("world"))
```

The estimated reading time at the top of each post is calculated from the word count.
