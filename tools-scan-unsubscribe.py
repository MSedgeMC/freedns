#!/usr/bin/env python3
"""freedns.my - turn replies that say "unsubscribe" into mail-blacklist rows.

The sending mailboxes are ordinary IMAP accounts on the same provider as SMTP. This walks each of them,
reads the messages received since the last run, and for every one whose subject or first lines say
"unsubscribe" (or "退订"), adds the sender to mail_blacklist through the site's own PHP helper.

    python3 tools-scan-unsubscribe.py --dry-run
    python3 tools-scan-unsubscribe.py

Run it from cron a few times a day. It keeps a small state file so a message is only looked at once.
"""

import argparse
import email
import imaplib
import json
import os
import re
import subprocess
import sys

ROOT = "/www/wwwroot/freedns.my"
PHP = "/www/server/php/82/bin/php"
STATE = "/tmp/unsubscribe-scan-state.json"

WORDS = ("unsubscribe", "un-subscribe", "remove me", "stop mailing", "退订", "取消订阅", "别再发")


def setting(name: str) -> str:
    out = subprocess.run(
        [PHP, "-r", 'require "%s/inc/bootstrap.php"; echo (string)setting("%s", "");' % (ROOT, name)],
        capture_output=True, text=True,
    )
    return out.stdout.strip()


def accounts():
    host = setting("smtp_host")
    out = []
    for key, user_key, pass_key in (
        ("", "smtp_user", "smtp_pass"),
        ("2", "smtp_user_2", "smtp_pass_2"),
        ("3", "smtp_user_3", "smtp_pass_3"),
        ("4", "smtp_user_4", "smtp_pass_4"),
    ):
        user = setting(user_key)
        password = setting(pass_key)
        if user and password:
            out.append({"slot": key or "1", "user": user, "pass": password, "host": host})
    return out


def load_state():
    try:
        with open(STATE, encoding="utf-8") as fh:
            return json.load(fh)
    except Exception:
        return {}


def save_state(state):
    with open(STATE, "w", encoding="utf-8") as fh:
        json.dump(state, fh)


def add_address(address: str, source: str) -> bool:
    code = ('require "%s/inc/bootstrap.php";'
            'echo mail_blacklist_add(%s, %s) ? "1" : "0";') % (
        ROOT, json.dumps(address), json.dumps(source))
    out = subprocess.run([PHP, "-r", code], capture_output=True, text=True)
    return out.stdout.strip() == "1"


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args()

    state = load_state()
    total = 0

    for acc in accounts():
        label = acc["slot"] + "-" + acc["user"]
        try:
            box = imaplib.IMAP4_SSL(acc["host"], 993 if re.search(r"993", str(os.environ.get("IMAP_PORT", ""))) is None else 993)
            box.login(acc["user"], acc["pass"])
            box.select("INBOX")
        except Exception as exc:  # noqa: BLE001
            print("%s: cannot open INBOX: %r" % (label, exc))
            continue

        last_uid = int(state.get(label, 0))
        _typ, data = box.uid("search", None, "ALL")
        uids = [int(u) for u in (data[0] or b"").split()] if data and data[0] else []
        fresh = [u for u in uids if u > last_uid]

        for uid in fresh:
            _typ, parts = box.uid("fetch", str(uid), "(RFC822)")
            if not parts or not isinstance(parts[0], tuple):
                continue
            msg = email.message_from_bytes(parts[0][1])
            sender = email.utils.parseaddr(msg.get("From", ""))[1].lower()
            subject = str(msg.get("Subject", "") or "")
            body = ""
            if msg.is_multipart():
                for part in msg.walk():
                    if part.get_content_type() == "text/plain":
                        try:
                            body = part.get_payload(decode=True).decode("utf-8", "replace")
                        except Exception:
                            body = ""
                        break
            else:
                try:
                    body = msg.get_payload(decode=True).decode("utf-8", "replace")
                except Exception:
                    body = ""

            haystack = (subject + "\n" + body[:2000]).lower()
            if sender and any(w in haystack for w in WORDS):
                print("  unsubscribe from %s (%s)" % (sender, label))
                if not args.dry_run and add_address(sender, "imap"):
                    total += 1
            state[label] = max(int(state.get(label, 0)), uid)

        try:
            box.logout()
        except Exception:
            pass

    if not args.dry_run:
        save_state(state)

    print("done: %d address(es) added%s" % (total, " (dry run)" if args.dry_run else ""))
    return 0


if __name__ == "__main__":
    sys.exit(main())
