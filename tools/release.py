#!/usr/bin/env python3
"""Build the Nextcloud installation archive from a reviewed app directory."""

import argparse
import gzip
import hashlib
import io
import json
from pathlib import Path
import re
import tarfile
import xml.etree.ElementTree as ET


APP = "mailcow_integration"
SOURCE = Path(__file__).resolve().parents[1] / APP
DIRECTORIES = {"appinfo", "css", "img", "js", "l10n", "lib", "templates"}
EXTENSIONS = {".css", ".js", ".json", ".php", ".svg", ".xml"}


def files(app_dir):
    result = {"COPYING": (app_dir / "COPYING").read_bytes()}
    for dirname in sorted(DIRECTORIES):
        directory = app_dir / dirname
        if not directory.is_dir() or directory.is_symlink():
            raise ValueError(f"Missing or invalid app directory: {dirname}")
        for path in sorted(directory.rglob("*")):
            name = path.relative_to(app_dir).as_posix()
            if path.is_symlink() or not (path.is_dir() or path.suffix in EXTENSIONS):
                raise ValueError(f"Unexpected release entry: {name}")
            if path.is_file():
                result[name] = path.read_bytes()
    return result


def archive(app_dir, output_dir, signed):
    contents = files(app_dir)
    info = ET.fromstring(contents["appinfo/info.xml"])
    version = info.findtext("version", "")
    if info.findtext("id") != APP or not re.fullmatch(r"\d+\.\d+\.\d+", version):
        raise ValueError("Invalid app ID or version in appinfo/info.xml")
    if not all(info.findtext(field, "").startswith("https://") for field in ("bugs", "repository")):
        raise ValueError("Set the public source repository and issue tracker in appinfo/info.xml")

    signature = contents.pop("appinfo/signature.json", None)
    if signed:
        if signature is None:
            raise ValueError("Sign the staging directory with Nextcloud integrity:sign-app first")
        data = json.loads(signature)
        expected = {name: hashlib.sha512(content).hexdigest() for name, content in contents.items()}
        if expected != data.get("hashes") or not data.get("certificate") or not data.get("signature"):
            raise ValueError("The signature file does not describe this exact package")
        contents["appinfo/signature.json"] = signature
    elif signature is not None:
        raise ValueError("Use --signed for a signed staging directory")

    output_dir.mkdir(parents=True, exist_ok=True)
    label = "" if signed else "-draft"
    target = output_dir / f"{APP}-{version}{label}.tar.gz"
    with target.open("wb") as raw, gzip.GzipFile(filename="", fileobj=raw, mode="wb", mtime=0) as compressed:
        with tarfile.open(fileobj=compressed, mode="w", format=tarfile.USTAR_FORMAT) as tar:
            for name, content in sorted(contents.items()):
                entry = tarfile.TarInfo(f"{APP}/{name}")
                entry.mode = 0o644
                entry.size = len(content)
                tar.addfile(entry, io.BytesIO(content))
    checksum = hashlib.sha256(target.read_bytes()).hexdigest()
    target.with_name(target.name + ".sha256").write_text(f"{checksum}  {target.name}\n", encoding="ascii", newline="\n")
    return target


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--app-dir", type=Path, default=SOURCE)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--signed", action="store_true", help="Require a fresh Nextcloud file signature")
    args = parser.parse_args()
    app_dir, output = args.app_dir.resolve(), args.output.resolve()
    if output.is_relative_to(app_dir):
        parser.error("The output directory must be outside the app directory")
    try:
        print(archive(app_dir, output, args.signed))
    except (OSError, ValueError, ET.ParseError) as error:
        parser.exit(1, f"{error}\n")


if __name__ == "__main__":
    main()
