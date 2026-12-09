#!/usr/bin/env python3
"""Regenerate or verify pinned Security PHP bindings (build-time only)."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--check', action='store_true')
parser.add_argument('--spec-dir', type=Path)
args = parser.parse_args()
manifest_path = ROOT / 'resources/security-contract.json'
manifest = json.loads(manifest_path.read_text())
wire = manifest['wire']
version = subprocess.check_output(['protoc', '--version'], text=True).strip()
if version != wire['compiler']:
    raise SystemExit('Use pinned compiler: ' + wire['compiler'])
proto = ROOT / 'resources/security-wire/proto'
files = sorted(proto.rglob('*.proto'))
if args.spec_dir:
    for path in files:
        original = subprocess.check_output(['git', '-C', str(args.spec_dir), 'show', wire['commit'] + ':proto/' + str(path.relative_to(proto))])
        if path.read_bytes() != original:
            raise SystemExit('Pinned source mismatch: ' + str(path.relative_to(ROOT)))
    for path in sorted((ROOT / 'tests/security/wire/spec').rglob('*')):
        if path.is_file():
            relative = path.relative_to(ROOT / 'tests/security/wire/spec')
            original = subprocess.check_output(['git', '-C', str(args.spec_dir), 'show', wire['commit'] + ':test-vectors/security-wire-v1/' + str(relative)])
            if path.read_bytes() != original:
                raise SystemExit('Pinned vector mismatch: ' + str(relative))
with tempfile.TemporaryDirectory(prefix='beacon-security-proto-') as directory:
    subprocess.run(['protoc', '-I', str(proto), '--php_out=' + directory, *map(str, files)], check=True)
    generated = ROOT / 'src/Security/Generated'
    actual = {str(path.relative_to(ROOT)): hashlib.sha256(path.read_bytes()).hexdigest() for path in files}
    outputs = {}
    for path in sorted(Path(directory).rglob('*.php')):
        target = generated / path.relative_to(directory)
        outputs[str(target.relative_to(ROOT))] = hashlib.sha256(path.read_bytes()).hexdigest()
        if args.check:
            if not target.exists() or target.read_bytes() != path.read_bytes():
                raise SystemExit('Generated artifact drift: ' + str(target.relative_to(ROOT)))
        else:
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(path.read_bytes())
    if set(outputs) != {str(p.relative_to(ROOT)) for p in generated.rglob('*.php')}:
        raise SystemExit('Unexpected generated files')
    if args.check:
        if actual != wire['source_sha256'] or outputs != wire['generated_sha256']:
            raise SystemExit('Security provenance drift')
    else:
        wire['source_sha256'] = actual
        wire['generated_sha256'] = outputs
        manifest_path.write_text(json.dumps(manifest, indent=2) + '\n')
print('Security protobuf sources and 30 generated files match the pinned compiler/provenance.')
