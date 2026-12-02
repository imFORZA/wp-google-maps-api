"""Fail while .travis.yml contains a plaintext Travis Slack room credential.

The checks follow the Travis CI notification path at the revisions that were
current when this repository's Travis config was committed (2017-02-03):

- travis-hub 03b408963b25bbe9c0c497bcf20e9ad299fec437
  lib/travis/addons/handlers/base.rb
  lib/travis/addons/handlers/slack.rb
  lib/travis/addons/config.rb
  lib/travis/addons/config/notify.rb
  lib/travis/secure_config.rb
- travis-tasks d89dd8c1901eab31d4e96cff1397cac2587ba3f5
  lib/travis/task.rb
  lib/travis/addons/slack/task.rb

A plaintext ``account:token`` (optional ``#channel``) slack value is kept as a
room target, accepted by Slack::Task#illegal_format?, and posted to
``https://<account>.slack.com/services/hooks/travis``. These tests do not
contact Slack or Travis. They pass once that plaintext value is removed or
replaced with a Travis ``secure:`` value.

The gulp ``zip`` task is covered separately. gulp 3.9.1 selects files through
vinyl-fs 0.3.14 and glob-stream 3.1.18, which defaults ``dot`` to false, so
``.travis.yml`` is not archived. That test passes today.
"""

import os
import re
import subprocess
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[1]
TRAVIS_FILE = ROOT / ".travis.yml"

# Slack::Task#illegal_format? (travis-tasks slack/task.rb) is the inverse.
ROOM_PATTERN = re.compile(r"^[a-zA-Z0-9-]+:[a-zA-Z0-9_-]+(#.+)?$")
# One-line form, including a commented-out line. Commenting the line leaves
# the credential in the file, so it still counts.
SLACK_SCALAR_LINE = re.compile(
    r"^(?:#\s*)?slack:\s*(['\"]?)([a-zA-Z0-9-]+:[a-zA-Z0-9_-]+(?:#\S+)?)\1\s*(?:#.*)?$"
)


class Map(dict):
    """YAML mapping that keeps every duplicate key, not only the last one."""

    def __init__(self, pairs):
        super().__init__()
        self.pairs = pairs
        for key, value in pairs:
            self[key] = value


class MultiLoader(yaml.SafeLoader):
    pass


def _construct_map(loader, node):
    pairs = []
    for key_node, value_node in node.value:
        key = loader.construct_object(key_node, deep=True)
        value = loader.construct_object(value_node, deep=True)
        pairs.append((key, value))
    return Map(pairs)


MultiLoader.add_constructor(
    yaml.resolver.BaseResolver.DEFAULT_MAPPING_TAG,
    _construct_map,
)


def load_travis(text):
    return yaml.load(text, Loader=MultiLoader)


def normalize_array(value):
    """Travis::Addons::Config#normalize_array (config.rb)."""
    if not isinstance(value, (list, str)):
        return value
    items = value if isinstance(value, list) else [value]
    normalized = []
    for item in items:
        if item is None:
            continue
        parts = item.split(",") if isinstance(item, str) else [item]
        for part in parts:
            if isinstance(part, str):
                part = part.strip()
                if part:
                    normalized.append(part)
            elif part is not None:
                normalized.append(part)
    return normalized


def _is_secure_wrapper(value):
    return isinstance(value, dict) and "secure" in value and set(value) <= {"secure"}


def room_targets(slack_config):
    """Travis::Addons::Handlers::Slack#targets via Config#values(:slack, :rooms).

    A string slack value is itself the room list. A hash uses its ``rooms``
    key. ``secure:`` values are decrypted only with the repository key
    (SecureConfig#decrypt_element); without that key they are not room strings.
    """
    if slack_config is None or slack_config is False:
        return []
    if _is_secure_wrapper(slack_config):
        return []
    if isinstance(slack_config, dict):
        value = slack_config.get("rooms", slack_config.get("slack"))
    else:
        value = slack_config
    if _is_secure_wrapper(value):
        return []
    if isinstance(value, list):
        plain = []
        for item in value:
            if _is_secure_wrapper(item) or item is None:
                continue
            plain.append(item)
        value = plain
    if not isinstance(value, (list, str)):
        return []
    targets = normalize_array(value)
    return [target for target in targets if isinstance(target, str)]


def legal_room(target):
    """True when Slack::Task#illegal_format? is false and #parse would post."""
    if not isinstance(target, str) or ROOM_PATTERN.match(target) is None:
        return False
    account, appendix = target.split(":", 1)
    token, _separator, _channel = appendix.partition("#")
    return bool(account) and bool(token)


def slack_configs(document):
    found = []

    def walk(node):
        if isinstance(node, Map):
            for key, value in node.pairs:
                if key == "notifications":
                    found.append(value)
                walk(value)
        elif isinstance(node, list):
            for item in node:
                walk(item)

    walk(document)
    configs = []
    for notifications in found:
        if not isinstance(notifications, Map):
            continue
        for key, value in notifications.pairs:
            if key == "slack":
                configs.append(value)
    return configs


def slack_scalar_lines(text):
    rooms = []
    for raw_line in text.splitlines():
        match = SLACK_SCALAR_LINE.match(raw_line.strip())
        if match:
            rooms.append(match.group(2))
    return rooms


def plaintext_slack_rooms(text):
    rooms = list(slack_scalar_lines(text))
    try:
        document = load_travis(text)
    except yaml.YAMLError:
        document = None
    if document is not None:
        for config in slack_configs(document):
            rooms.extend(room_targets(config))
    # Preserve order, drop duplicates, never log the values.
    unique = []
    for room in rooms:
        if room not in unique:
            unique.append(room)
    return unique


def hook_posts(rooms):
    """Rooms Slack::Task#process would POST. Token values are not returned."""
    posts = []
    for room in rooms:
        if not legal_room(room):
            continue
        account, appendix = room.split(":", 1)
        _token, _separator, channel = appendix.partition("#")
        posts.append({
            "host": account + ".slack.com",
            "path": "/services/hooks/travis",
            "channel": ("#" + channel) if channel else None,
        })
    return posts


def zip_source_paths():
    """Files gulp's zip task would archive, using the installed glob-stream.

    gulpfile.js passes ZIP_SRC_ARR to gulp.src with only ``base`` set.
    vinyl-fs 0.3.14 forwards that to glob-stream, which sets ``dot`` to false
    unless the caller passed a boolean. gulp-zip 3.2.0 then archives each
    selected file and does not apply a second dotfile filter.
    """
    script = r"""
const fs = require('fs');
const gs = require('glob-stream');
const src = fs.readFileSync('gulpfile.js', 'utf8');
const match = src.match(/var ZIP_SRC_ARR = (\[[\s\S]*?\])/);
if (!match) {
  console.error('ZIP_SRC_ARR missing');
  process.exit(2);
}
const patterns = eval(match[1]);
const names = [];
gs.create(patterns, {cwd: process.cwd()}).on('data', (file) => {
  names.push(file.path);
}).on('end', () => {
  process.stdout.write(names.join('\n'));
}).on('error', (error) => {
  console.error(error && error.message ? error.message : error);
  process.exit(1);
});
"""
    completed = subprocess.run(
        ["node", "-e", script],
        cwd=str(ROOT),
        check=True,
        capture_output=True,
        text=True,
    )
    return [line for line in completed.stdout.splitlines() if line]


class TravisSlackCredentialTests(unittest.TestCase):
    def test_placeholder_room_is_posted_without_a_channel(self):
        """Lock the stand-in to travis-tasks spec 'team-1:token-1'."""
        posts = hook_posts(["team-1:token-1"])
        self.assertEqual(len(posts), 1)
        self.assertEqual(posts[0]["host"], "team-1.slack.com")
        self.assertEqual(posts[0]["path"], "/services/hooks/travis")
        self.assertIsNone(posts[0]["channel"])
        self.assertEqual(hook_posts(["not a room"]), [])
        self.assertEqual(room_targets({"rooms": {"secure": "encrypted"}}), [])
        self.assertEqual(room_targets({"secure": "encrypted"}), [])

    def test_commented_slack_room_is_still_a_credential(self):
        sample = "notifications:\n  # slack: team-1:token-1\n"
        self.assertEqual(len(hook_posts(plaintext_slack_rooms(sample))), 1)
        absent = "notifications:\n  email:\n    on_success: never\n"
        secure = "notifications:\n  slack:\n    rooms:\n      secure: encrypted-placeholder\n"
        self.assertEqual(hook_posts(plaintext_slack_rooms(absent)), [])
        self.assertEqual(hook_posts(plaintext_slack_rooms(secure)), [])

    def test_committed_travis_config_has_no_plaintext_slack_room(self):
        text = TRAVIS_FILE.read_text(encoding="utf-8")
        rooms = plaintext_slack_rooms(text)
        posts = hook_posts(rooms)
        self.assertEqual(
            len(posts),
            0,
            "plaintext Slack room credential in .travis.yml notifications "
            "is accepted by the Travis Slack task and would be posted to "
            "the Travis Slack hook",
        )

    def test_plugin_zip_does_not_package_plaintext_slack_room(self):
        packaged = []
        for path in zip_source_paths():
            if not os.path.isfile(path):
                continue
            try:
                text = Path(path).read_text(encoding="utf-8")
            except UnicodeDecodeError:
                continue
            posts = hook_posts(plaintext_slack_rooms(text))
            if posts:
                packaged.append(os.path.basename(path))
        self.assertEqual(
            packaged,
            [],
            "gulp zip output contains a plaintext Travis Slack room credential",
        )


if __name__ == "__main__":
    unittest.main()
