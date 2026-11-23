# Docling deployment

This directory owns the Docling API, RQ workers, and custom worker images.
It is intentionally separate from `_docker_production`, which remains the
upstream Docker Compose production template.

## Layout

```text
deploy/docling/
  k8s/                 Kubernetes API, RQ workers, and Service
  images/             A100/V100 Dockerfiles, patch, build script, image docs
```

## Apply

```bash
kubectl apply -f deploy/docling/k8s/docling-rq.yaml
kubectl apply -f deploy/docling/k8s/docling.yaml
```

## Build images

See `deploy/docling/images/README.md`.

## CI

`.github/workflows/docling-workers.yml` validates Docling-only changes.
Image builds are manual because the CUDA images are too large for a normal
GitHub-hosted runner. Trigger the workflow manually and select a runner with
enough disk and Docker access.

The normal HAWKI app deploy workflows ignore `deploy/docling/**`.
