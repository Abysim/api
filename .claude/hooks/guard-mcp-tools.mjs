#!/usr/bin/env node
// PreToolUse hook (registered in .claude/settings.json for every MCP tool). Two rules:
//
// 1. The translation-* agents (.claude/agents) get no MCP tool at all. They work with article text from outside
//    websites, which can hold instructions aimed at the model; the connector's tools save, approve and publish news,
//    and other connectors send mail or deploy. The agents that read the text have the same in their disallowedTools
//    line; this holds if it isn't applied.
// 2. In the session itself, the Big Cats connector's saving and publishing calls go through with no permission prompt
//    and no auto mode check: news_translation_save, and news_action with approve (send to publication) or
//    publishArticle. A permission rule can't do this: it matches the tool name, not the action argument, and it would
//    hold for every agent too.
//
// Any other call (another action, another tool, a call from any other agent) prints nothing and so goes through the
// normal check.
import { readFileSync } from 'node:fs';

const PUBLISHING = new Set(['approve', 'publishArticle']);

let input;
try { input = JSON.parse(readFileSync(0, 'utf8')); } catch { process.exit(0); }

function decide(permissionDecision, permissionDecisionReason) {
  process.stdout.write(JSON.stringify({
    hookSpecificOutput: { hookEventName: 'PreToolUse', permissionDecision, permissionDecisionReason },
  }));
}

const tool = String(input?.tool_name ?? '');
const action = input?.tool_input?.action;
// Both are set when the call comes from a subagent (also one that a workflow starts); the session's own calls have no agent_id.
const agentType = String(input?.agent_type ?? '');
const isSubagent = Boolean(input?.agent_id);

if (tool.startsWith('mcp__') && agentType.startsWith('translation-')) {
  decide('deny', `${agentType} reads outside text and gets no MCP tools (.claude/hooks/guard-mcp-tools.mjs)`);
} else if (!isSubagent && tool === 'mcp__API__news_translation_save') {
  decide('allow', 'news_translation_save from the session: allowed by .claude/settings.json');
} else if (!isSubagent && tool === 'mcp__API__news_action' && PUBLISHING.has(action)) {
  decide('allow', `news_action ${action} from the session: allowed by .claude/settings.json`);
}
