#!/usr/bin/env python3
"""Patch docling-jobkit Markdown export for DOCLING_MD_TRAVERSE_PICTURES.

The custom image is pinned to docling-serve v1.37.0 / docling-jobkit 3.8.x.
This script patches the exact Markdown export call sites in that version and
fails the build if the expected source is not found. That avoids producing an
image that silently ignores the setting.
"""

from __future__ import annotations

import importlib.util
import shutil
import sys
from pathlib import Path

HELPER = """

def _md_traverse_pictures() -> bool:
    \"\"\"Return whether Markdown export should traverse picture children.\"\"\"
    return os.getenv("DOCLING_MD_TRAVERSE_PICTURES", "").strip().lower() in {
        "1",
        "true",
        "yes",
        "on",
    }
"""


def find_jobkit() -> Path:
    spec = importlib.util.find_spec("docling_jobkit")
    if spec is None or spec.submodule_search_locations is None:
        raise SystemExit("docling_jobkit is not installed")
    return Path(next(iter(spec.submodule_search_locations)))


def replace_once(text: str, old: str, new: str, label: str) -> str:
    count = text.count(old)
    if count != 1:
        raise SystemExit(f"{label}: expected 1 occurrence, found {count}")
    return text.replace(old, new, 1)


def patch_export(path: Path) -> None:
    text = path.read_text(encoding="utf-8")

    if "def _md_traverse_pictures" not in text:
        if "\nimport os\n" not in text:
            text = replace_once(
                text,
                "import json\nimport logging\n",
                "import json\nimport logging\nimport os\n",
                f"{path.name}: import os",
            )
        text = replace_once(
            text,
            "_log = logging.getLogger(__name__)\n",
            "_log = logging.getLogger(__name__)\n" + HELPER,
            f"{path.name}: helper",
        )

    text = replace_once(
        text,
        """        exportable_document.document.save_as_markdown(
            filename=fname,
            artifacts_dir=artifacts_dir,
            image_mode=image_export_mode,
            page_break_placeholder=md_page_break_placeholder or None,
            compact_tables=md_compact_tables,
        )""",
        """        exportable_document.document.save_as_markdown(
            filename=fname,
            artifacts_dir=artifacts_dir,
            image_mode=image_export_mode,
            page_break_placeholder=md_page_break_placeholder or None,
            compact_tables=md_compact_tables,
            traverse_pictures=_md_traverse_pictures(),
        )""",
        f"{path.name}: save_as_markdown",
    )
    path.write_text(text, encoding="utf-8")


def patch_results(path: Path) -> None:
    text = path.read_text(encoding="utf-8")

    if "_md_traverse_pictures," not in text:
        text = replace_once(
            text,
            "    _materialize_document_exports,\n",
            "    _materialize_document_exports,\n    _md_traverse_pictures,\n",
            f"{path.name}: import helper",
        )

    text = replace_once(
        text,
        """            document.md_content = new_doc.export_to_markdown(
                image_mode=image_mode,
                page_break_placeholder=md_page_break_placeholder or None,
                compact_tables=md_compact_tables,
            )""",
        """            document.md_content = new_doc.export_to_markdown(
                image_mode=image_mode,
                page_break_placeholder=md_page_break_placeholder or None,
                compact_tables=md_compact_tables,
                traverse_pictures=_md_traverse_pictures(),
            )""",
        f"{path.name}: md_content",
    )

    text = replace_once(
        text,
        """        markdown = exportable_document.document.export_to_markdown(
            image_mode=ImageRefMode.PLACEHOLDER
        )""",
        """        markdown = exportable_document.document.export_to_markdown(
            image_mode=ImageRefMode.PLACEHOLDER,
            traverse_pictures=_md_traverse_pictures(),
        )""",
        f"{path.name}: num_characters",
    )
    path.write_text(text, encoding="utf-8")


def patch_results_processor(path: Path) -> None:
    text = path.read_text(encoding="utf-8")

    if "_md_traverse_pictures," not in text:
        text = replace_once(
            text,
            "from docling_jobkit.convert.export import (\n    _processor_requires_chunks,\n",
            "from docling_jobkit.convert.export import (\n    _md_traverse_pictures,\n    _processor_requires_chunks,\n",
            f"{path.name}: import helper",
        )

    text = replace_once(
        text,
        "                data = conv_res.document.export_to_markdown()\n",
        """                data = conv_res.document.export_to_markdown(
                    traverse_pictures=_md_traverse_pictures()
                )
""",
        f"{path.name}: export_to_markdown",
    )
    path.write_text(text, encoding="utf-8")


def remove_pycache(jobkit: Path) -> None:
    for path in jobkit.rglob("__pycache__"):
        if path.is_dir():
            shutil.rmtree(path, ignore_errors=True)


def main() -> int:
    jobkit = find_jobkit()
    print(f"patching docling_jobkit at {jobkit}")

    patch_export(jobkit / "convert" / "export.py")
    patch_results(jobkit / "convert" / "results.py")
    patch_results_processor(jobkit / "convert" / "results_processor.py")
    remove_pycache(jobkit)

    # Importing catches syntax or import errors. results_processor is CLI-only
    # and may pull optional dependencies, so it is compiled but not imported
    # here.
    sys.path.insert(0, str(jobkit.parent))
    from docling_jobkit.convert.export import _md_traverse_pictures  # noqa: F401
    from docling_jobkit.convert import results  # noqa: F401
    results_processor_path = jobkit / "convert" / "results_processor.py"
    compile(
        results_processor_path.read_text(encoding="utf-8"),
        str(results_processor_path),
        "exec",
    )

    print("patched docling_jobkit Markdown export successfully")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
