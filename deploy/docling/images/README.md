# Custom docling-serve worker images

Both images are based on the same upstream release and apply the same
`docling-jobkit` patch. The V100 image additionally restores the cu126 torch
wheels because the upstream cu128 build no longer contains V100 kernels.

This directory is the complete Docker build context. The main HAWKI image
builds from the repository root; `/deploy` is excluded there by `.dockerignore`.

## Build

```bash
./deploy/docling/images/build.sh
```

Build without pushing:

```bash
PUSH=0 ./deploy/docling/images/build.sh
```

Use an immutable tag prefix:

```bash
TAG="sha-$(git rev-parse --short HEAD)" ./deploy/docling/images/build.sh
```

Defaults produce the currently deployed tags:

- `docling-serve-traverse:v1.37.0-cu128`
- `docling-serve-v100:v1.37.0-cu126-traverse`

The option is off by default. Enable it in the worker deployment with
`DOCLING_MD_TRAVERSE_PICTURES=true`.

## Live digests

- A100: `sha256:80eb46a3da193bb0701c0b003d5e4e7832ceb8e230c5cbd68f1353cedb050c6a`
- V100: `sha256:5814106d37797061cae71661dd9bc0a5df7804aafecfd41bb99c35cd4f41a6cc`
