# V100 (sm_70) compatible docling-serve image.
#
# The upstream cu128 image uses torch 2.11+cu128, whose binaries no longer
# include V100 kernels. The cu126 build of the same torch release still
# includes sm_70.
FROM quay.io/docling-project/docling-serve-cu128:v1.37.0

USER 0

RUN /opt/app-root/bin/pip install \
        --no-cache-dir \
        --force-reinstall \
        --index-url https://download.pytorch.org/whl/cu126 \
        --extra-index-url https://pypi.org/simple \
        torch==2.11.0+cu126 \
        torchvision==0.26.0+cu126 \
        "Pillow<13" \
    && /opt/app-root/bin/python -c \
        "import torch, torchvision; print('torch', torch.__version__); print('torchvision', torchvision.__version__); print('cuda', torch.version.cuda)" \
    && chown -R 1001:0 /opt/app-root

USER 1001
