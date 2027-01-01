# Releasing Mailcow Integration

## Build and test a draft

```bash
python3 tools/release.py --output dist
LAB_RELEASE_ARCHIVE="$PWD/dist/mailcow_integration-0.5.0-draft.tar.gz" \
  bash tests/isolated.sh nextcloud:35-apache
```

Validate `mailcow_integration/appinfo/info.xml` with the [Nextcloud App Store schema](https://apps.nextcloud.com/schema/apps/info.xsd). For SSO coverage, set `LAB_OIDC_APP_DIR` to the extracted OIDC Identity Provider 2.6.5 app. Keep the compatibility bounds aligned with the versions covered by the tests.

## Publish a signed release

1. Request an App Store signing certificate for `mailcow_integration`. The maintainer submits the CSR and confirms the required sign-off. Keep the signing private key outside this repository. [Obtain a Nextcloud app certificate](https://nextcloudappstore.readthedocs.io/en/latest/developer.html#obtaining-a-certificate)
2. Extract a clean draft archive into a signing directory. From a test Nextcloud installation, run `occ integrity:sign-app` with the issued certificate, the private key and the staging path. Verify the signed app with `occ integrity:check-app mailcow_integration` after installing it on the test instance. [Nextcloud code signing](https://docs.nextcloud.com/server/stable/developer_manual/app_publishing_maintenance/code_signing.html)
3. Package the signed directory with `python3 tools/release.py --app-dir /path/to/mailcow_integration --output dist --signed`. Run the isolated tests against that archive. The script checks the hashes in `appinfo/signature.json` against the files in the package.
4. Publish the exact signed archive and its checksum as release assets. Sign the archive bytes with the same app key and submit the archive URL and detached signature to the Nextcloud App Store. [App Store release upload](https://nextcloudappstore.readthedocs.io/en/latest/developer.html)
