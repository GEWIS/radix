import os
import sys
import urllib.request

# A healthy worker process does not prove its blueprint run has finished. The SCIM source is
# created by that run, so a successful response from its configuration endpoint proves both.
# The worker itself listens on 9000 in this image, so the public localhost URL would hit the
# worker instead of the server. The health probe talks to the server over the Compose network.
health_url = os.environ.get("WORKER_HEALTH_URL", os.environ["AUTHENTIK_PUBLIC_URL"]).rstrip("/")
token = os.environ["SCIM_AUTHENTIK_TOKEN"]
request = urllib.request.Request(
    f"{health_url}/source/scim/radix/v2/ServiceProviderConfig",
    headers={"Authorization": f"Bearer {token}"},
)
try:
    with urllib.request.urlopen(request, timeout=5) as response:
        if response.status != 200:
            raise RuntimeError(f"unexpected status {response.status}")
except Exception as error:
    print(f"The SCIM source is not ready: {error}", file=sys.stderr)
    sys.exit(1)
