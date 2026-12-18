#!/usr/bin/env node
// PreToolUse hook (registered in .claude/settings.json for mcp__API__news_action): lets the Big Cats
// connector's news_action through with no permission prompt and no auto mode check, but only for the
// publishing actions: approve (send to publication) and publishArticle. Any other action (decline, offtopic,
// delete_record, full_reset, reset, republish, ...) prints nothing and so goes through the normal check.
// A permission rule can't do this: it matches the tool name, not the action argument.
import { readFileSync } from 'node:fs';

const ALLOWED = new Set(['approve', 'publishArticle']);

let input;
try { input = JSON.parse(readFileSync(0, 'utf8')); } catch { process.exit(0); }

const action = input?.tool_input?.action;
if (/__news_action$/.test(input?.tool_name ?? '') && ALLOWED.has(action)) {
  process.stdout.write(JSON.stringify({
    hookSpecificOutput: {
      hookEventName: 'PreToolUse',
      permissionDecision: 'allow',
      permissionDecisionReason: `news_action ${action}: allowed by .claude/settings.json`,
    },
  }));
}
