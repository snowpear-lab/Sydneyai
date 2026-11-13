import json
import urllib.request
from pathlib import Path

credentials = dict(
    line.split("=", 1)
    for line in Path("/home/ubuntu/sydneyai/admin-credentials").read_text().splitlines()
)
body = json.dumps({"account": credentials["username"], "password": credentials["password"]}).encode()
request = urllib.request.Request(
    "http://127.0.0.1:3001/api/auth/login",
    data=body,
    headers={"Content-Type": "application/json"},
)
with urllib.request.urlopen(request, timeout=30) as response:
    result = json.load(response)
    if not result.get("data", {}).get("token"):
        raise SystemExit("Admin login did not return a token")
print("Administrator login verified")
