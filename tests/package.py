"""Build and inspect a release from the current worktree without staging/committing."""
import json
from pathlib import Path
import re
import subprocess
import sys
import zipfile

root = Path(__file__).resolve().parents[1]
destination = Path(sys.argv[1])
names = subprocess.check_output(["git", "ls-files", "-cz", "--cached", "--others", "--exclude-standard"], cwd=root).split(b"\0")
names = sorted({name.decode() for name in names if name and (root / name.decode()).is_file()})
attrs = subprocess.check_output(["git", "check-attr", "-z", "--stdin", "export-ignore"], cwd=root, input=("\0".join(names) + "\0").encode()).decode().split("\0")
excluded = {attrs[i] for i in range(0, len(attrs) - 1, 3) if attrs[i + 2] == "set"}
names = [name for name in names if name not in excluded]
manifest = json.loads((root / "composer.json").read_text())
assert manifest["require"] == {"php": ">=7.4"}, "Unexpected runtime dependency"
assert "config" not in manifest or "allow-plugins" not in manifest["config"], "Unexpected Composer plugin"
assert not any(name.startswith((".", "vendor/", "tests/")) for name in names), "Tests, agent or Git files in the archive"
assert "docs/WORDPRESS-7.1-IMPLEMENTATION-REVIEW.md" not in names, "Test evidence in the archive"
plugin = (root / "product-data-generator.php").read_text()
version = re.search(r"^ \* Version: (\S+)$", plugin, re.M).group(1)
assert f"'PRODUCT_DATA_GENERATOR_VERSION', '{version}'" in plugin, "Header and constant versions differ"
assert f"### {version}" in (root / "README.md").read_text(), "No changelog entry for this version"
assert re.search(r"^ \* License: GPL-2.0-or-later$", plugin, re.M) and manifest["license"] == "GPL-2.0-or-later", "Licence statements differ"
assert "GNU GENERAL PUBLIC LICENSE" in (root / "LICENSE").read_text(), "LICENSE is not the GPL"
for name in names:
    if name.endswith(".php"):
        code = (root / name).read_text()
        for legacy in ["WordPress\\AI_Client\\AI_Client", "prompt_with_wp_error", "AI_Client::init", "vendor/autoload.php", "namespace Psr\\", "namespace WordPress\\AiClient\\"]:
            assert legacy not in code, f"Legacy runtime reference in {name}: {legacy}"
with zipfile.ZipFile(destination, "w", zipfile.ZIP_DEFLATED) as archive:
    for name in names:
        archive.write(root / name, "product-data-generator/" + name)
with zipfile.ZipFile(destination) as archive:
    assert archive.testzip() is None
    assert len(archive.namelist()) == len(names)
print(f"PASS release archive {version}: {len(names)} files; no SDK, vendor autoloader, unscoped PSR, tests, or Git metadata")
print(destination)
