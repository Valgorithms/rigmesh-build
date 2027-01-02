# rigmesh-build

OS-agnostic content-addressed hermetic build runner, SHA-256 artifact cache (`SHA256SUMS.txt` + `build-manifest.json`), pluggable toolchain adapters, and distributed `rigmesh-jobs` build orchestration for **rigmesh** (PHP 8.6).

## Components

- **`Key\BuildKey`** (`rigmesh.build.key.v1`): Canonical SHA-256 cache keys combining toolchain ID/version, target, source revision, sorted input file digests, ordered build flags, OS environment, and architecture.
- **`Policy\BuildPolicy`**: Default-closed policy enforcing optional `rigmesh-storage` `PathConfinement` workspace jailing, toolchain allowlisting, artifact byte/count limits, timeout caps, remote/network opt-ins, and digest verification on cache reads.
- **`Cache\`**: `ArtifactEntry`, `BuildManifest` (`rigmesh.build.manifest.v1`), and `BuildArtifactCache` (atomic artifact storage, `SHA256SUMS.txt` generation, `verify()`, `lookup()` with tamper detection, `listKeys()`, and oldest-first `prune()`).
- **`Process\`**: `BuildProcessRunnerInterface` and cross-OS shell-free `ProcOpenBuildRunner` (temp-file stdout/stderr capture avoiding blocking anonymous pipes on Windows).
- **`Builder\`**: `BuildSpec` (`rigmesh.build.spec.v1`), `BuildResult` (`rigmesh.build.result.v1`), `BuildToolchainAdapterInterface`, `HermeticBuilder`, and built-in adapters:
  - `GenericCommandAdapter` (`generic`)
  - `CmakeToolchainAdapter` (`cmake`)
  - `GodotExportAdapter` (`godot`)
  - `ByondDreamMakerAdapter` (`byond`)
  - `ComposerPhpUnitAdapter` (`composer-phpunit`)
  - `GradleAndroidAdapter` (`gradle-android`)
- **`Job\BuildJobRunner`**: `rigmesh-jobs` runner executing:
  - `build.key`
  - `build.run`
  - `build.cache.list`
  - `build.cache.verify`
  - `build.cache.prune`

## Security & Privacy Defaults

- **Digest verification on read:** `BuildPolicy::$verifyCachedDigestsOnRead` defaults to `true`; tampered or corrupted cached artifacts fail loudly.
- **Symlink & traversal refusal:** Workspace and cache paths refuse symlinks and `..` traversal; jailed policies enforce `PathConfinement::resolveWithinRoot()`.
- **Sanitized output:** Policy, manifests, build results, and compiler error excerpts pass through `PrivacySanitizer` so host paths and secrets are redacted.

## Honest Provenance

- Offline PHPUnit tests covering `BuildKey`, `BuildPolicy`, `BuildArtifactCache`, toolchain adapters, `HermeticBuilder`, `ProcOpenBuildRunner` (executing real `PHP_BINARY`), and `BuildJobRunner` are `measured`.
- Live execution of external native toolchains (`cmake`, `godot`, DreamMaker `dm`, Android Gradle, Vulkan ICD) remains `untested` within this repository's offline test suite.

## Verification

```bash
composer install --no-interaction
composer test
```

## License

MIT — see [LICENSE](LICENSE).
