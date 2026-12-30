# GitHub releases

Distribute the plugin as the installable ZIP attached to a GitHub Release. The
automation does not publish to the WordPress plugin directory or its SVN repository.

1. Prepare a version bump on `master`: update the plugin header `Version`, the
   `Stable tag` in `readme.txt`, and the changelog.
2. Wait for the version bump to merge and pass the Verification Stack.
3. Push a matching numeric `major.minor.patch` Git tag on a commit reachable from
   `master`. Only this tag-push event can publish a release.
4. The workflow builds the ZIP on PHP 7.3 using the locked Composer runtime
   dependencies, checks the archive, and creates the GitHub Release with generated
   notes and the asset `ebanx-payment-gateway-for-woocommerce-<version>.zip`.

The installed directory remains `ebanx-payment-gateway-for-woocommerce/`.
A failed check stops the workflow before publication. An existing release is not
modified by re-running the workflow.

## Verify packaging without publishing

On a committed checkout with PHP 7.3+ (curl and JSON extensions), Composer 2,
Python 3, Git, ZIP and Unzip:

```sh
bash scripts/package-release.sh --current /tmp/woocommerce-package
```

This creates and validates only a local ZIP. Relevant pull requests run the same
packaging command and upload the result as a workflow artifact without publishing
any release. Download that artifact and upload the inner plugin ZIP in the
WordPress admin to exercise installation on a test site.
