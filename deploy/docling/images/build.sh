#!/usr/bin/env bash
# Build and push the custom docling-serve worker images.
#
# Run from anywhere:
#   ./deploy/docling/images/build.sh
#
# Build without pushing:
#   PUSH=0 ./deploy/docling/images/build.sh
#
# Override the image tag prefix:
#   TAG=sha-abc123 ./deploy/docling/images/build.sh
#
# If the Docker daemon requires sudo:
#   DOCKER="sudo docker" ./deploy/docling/images/build.sh
set -euo pipefail

cd "$(dirname "$0")"

REGISTRY="${REGISTRY:-registry.jsc.fz-juelich.de/kaas/rke2-clusters/blablador}"
TAG="${TAG:-v1.37.0}"
A100_IMAGE="${A100_IMAGE:-${REGISTRY}/docling-serve-traverse:${TAG}-cu128}"
V100_IMAGE="${V100_IMAGE:-${REGISTRY}/docling-serve-v100:${TAG}-cu126-traverse}"
DOCKER="${DOCKER:-docker}"
PUSH="${PUSH:-1}"

read -r -a DOCKER_CMD <<< "$DOCKER"

"${DOCKER_CMD[@]}" build -f Dockerfile.a100 -t "$A100_IMAGE" .
"${DOCKER_CMD[@]}" build -f Dockerfile.v100 -t "$V100_IMAGE" .

if [[ "$PUSH" == "1" ]]; then
    "${DOCKER_CMD[@]}" push "$A100_IMAGE"
    "${DOCKER_CMD[@]}" push "$V100_IMAGE"
fi

printf 'images:\n  %s\n  %s\n' "$A100_IMAGE" "$V100_IMAGE"
