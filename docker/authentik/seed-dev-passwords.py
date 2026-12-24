"""Set the development password on every user synced from the radix SCIM source."""

from os import environ

from django.contrib.auth.hashers import make_password
from django.db import transaction
from django.utils.timezone import now
from authentik.core.models import User
from authentik.stages.password.models import PasswordDevice

password_hash = make_password(environ["AUTHENTIK_DEFAULT_PASSWORD"])
changed_at = now()
users = list(User.objects.filter(scimsourceuser__source__slug="radix").distinct().order_by("pk"))
devices = {
    device.user_id: device
    for device in PasswordDevice.objects.filter(user__in=users)
}
created = []
updated = []
for user in users:
    if device := devices.get(user.pk):
        device.password = password_hash
        device.password_change_date = changed_at
        device.failed_attempts = 0
        device.locked_at = None
        updated.append(device)
    else:
        created.append(PasswordDevice(
            user=user,
            name="Password",
            password=password_hash,
            password_change_date=changed_at,
            failed_attempts=0,
        ))

with transaction.atomic():
    PasswordDevice.objects.bulk_create(created)
    PasswordDevice.objects.bulk_update(
        updated,
        [
            "password",
            "password_change_date",
            "failed_attempts",
            "locked_at",
        ],
    )

print(f"Set the development password for {len(users)} SCIM user(s).")
