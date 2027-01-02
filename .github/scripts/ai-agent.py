#!/usr/bin/env python3
"""Generic AI agent runner supporting multiple LLM providers.

Usage: ai-agent.py --prompt-file <file> [--max-turns N] [--time-limit SECONDS]

Environment:
  LLM_PROVIDER    Provider: mistral, claude, gemini, openai, grok (default: mistral)
  LLM_MODEL       Model override (default: provider-specific)
  MISTRAL_API_KEY Mistral AI Studio API key
  ANTHROPIC_API_KEY Anthropic API key
  GOOGLE_API_KEY  Google AI Studio API key
  OPENAI_API_KEY  OpenAI API key
  XAI_API_KEY     xAI API key
"""

import json
import os
import subprocess
import sys
import time
from pathlib import Path

PROVIDERS = {
    "mistral": {"key": "MISTRAL_API_KEY", "model": "mistral-large-latest"},
    "claude": {"key": "ANTHROPIC_API_KEY", "model": "claude-sonnet-4-20250514"},
    "gemini": {"key": "GOOGLE_API_KEY", "model": "gemini-2.0-flash"},
    "openai": {"key": "OPENAI_API_KEY", "model": "gpt-4o"},
    "grok": {"key": "XAI_API_KEY", "model": "grok-2-latest"},
}

TOOLS = [
    {
        "type": "function",
        "function": {
            "name": "read_file",
            "description": "Read the contents of a file",
            "parameters": {
                "type": "object",
                "properties": {"path": {"type": "string", "description": "File path"}},
                "required": ["path"],
            },
        },
    },
    {
        "type": "function",
        "function": {
            "name": "write_file",
            "description": "Write content to a file",
            "parameters": {
                "type": "object",
                "properties": {
                    "path": {"type": "string", "description": "File path"},
                    "content": {"type": "string", "description": "File content"},
                },
                "required": ["path", "content"],
            },
        },
    },
    {
        "type": "function",
        "function": {
            "name": "bash",
            "description": "Run a bash command",
            "parameters": {
                "type": "object",
                "properties": {"command": {"type": "string", "description": "Command to run"}},
                "required": ["command"],
            },
        },
    },
    {
        "type": "function",
        "function": {
            "name": "list_files",
            "description": "List files in a directory",
            "parameters": {
                "type": "object",
                "properties": {"path": {"type": "string", "description": "Directory path"}},
                "required": ["path"],
            },
        },
    },
    {
        "type": "function",
        "function": {
            "name": "done",
            "description": "Signal that the task is complete",
            "parameters": {
                "type": "object",
                "properties": {"summary": {"type": "string", "description": "Summary of what was done"}},
                "required": ["summary"],
            },
        },
    },
]


def execute_tool(name: str, args: dict) -> str:
    try:
        if name == "read_file":
            return Path(args["path"]).read_text()
        if name == "write_file":
            p = Path(args["path"])
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_text(args["content"])
            return f"Wrote {args['path']}"
        if name == "bash":
            r = subprocess.run(
                args["command"], shell=True, capture_output=True, text=True, timeout=120
            )
            return f"exit={r.returncode}\nstdout:\n{r.stdout}\nstderr:\n{r.stderr}"
        if name == "list_files":
            return "\n".join(str(p) for p in sorted(Path(args["path"]).rglob("*")))
        if name == "done":
            return "DONE"
        return f"Unknown tool: {name}"
    except Exception as e:
        return f"Error: {e}"


def call_mistral(messages: list, api_key: str, model: str) -> dict:
    from mistralai import Mistral

    client = Mistral(api_key=api_key)
    r = client.chat.complete(model=model, messages=messages, tools=TOOLS)
    msg = r.choices[0].message
    return {
        "content": msg.content or "",
        "tool_calls": [
            {"id": tc.id, "name": tc.function.name, "args": json.loads(tc.function.arguments)}
            for tc in (msg.tool_calls or [])
        ],
    }


def call_claude(messages: list, api_key: str, model: str) -> dict:
    import anthropic

    client = anthropic.Anthropic(api_key=api_key)
    system = next((m["content"] for m in messages if m["role"] == "system"), "")
    claude_msgs = [m for m in messages if m["role"] != "system"]
    tools = [
        {
            "name": t["function"]["name"],
            "description": t["function"]["description"],
            "input_schema": t["function"]["parameters"],
        }
        for t in TOOLS
    ]
    r = client.messages.create(
        model=model, max_tokens=4096, system=system, messages=claude_msgs, tools=tools
    )
    tool_calls = []
    content = ""
    for block in r.content:
        if block.type == "text":
            content += block.text
        elif block.type == "tool_use":
            tool_calls.append({"id": block.id, "name": block.name, "args": block.input})
    return {"content": content, "tool_calls": tool_calls}


def call_gemini(messages: list, api_key: str, model: str) -> dict:
    import google.generativeai as genai

    genai.configure(api_key=api_key)
    m = genai.GenerativeModel(model)
    history = []
    for msg in messages[:-1]:
        role = "user" if msg["role"] in ("user", "system") else "model"
        history.append({"role": role, "parts": [msg["content"]]})
    chat = m.start_chat(history=history)
    tools = [
        {
            "function_declarations": [
                {
                    "name": t["function"]["name"],
                    "description": t["function"]["description"],
                    "parameters": t["function"]["parameters"],
                }
                for t in TOOLS
            ]
        }
    ]
    r = chat.send_message(messages[-1]["content"], tools=tools)
    tool_calls = []
    content = ""
    for part in r.parts:
        if hasattr(part, "text"):
            content += part.text
        elif hasattr(part, "function_call"):
            fc = part.function_call
            tool_calls.append(
                {"id": fc.name, "name": fc.name, "args": dict(fc.args)}
            )
    return {"content": content, "tool_calls": tool_calls}


def call_openai(messages: list, api_key: str, model: str) -> dict:
    from openai import OpenAI

    client = OpenAI(api_key=api_key)
    r = client.chat.completions.create(model=model, messages=messages, tools=TOOLS)
    msg = r.choices[0].message
    return {
        "content": msg.content or "",
        "tool_calls": [
            {"id": tc.id, "name": tc.function.name, "args": json.loads(tc.function.arguments)}
            for tc in (msg.tool_calls or [])
        ],
    }


def call_grok(messages: list, api_key: str, model: str) -> dict:
    from openai import OpenAI

    client = OpenAI(api_key=api_key, base_url="https://api.x.ai/v1")
    r = client.chat.completions.create(model=model, messages=messages, tools=TOOLS)
    msg = r.choices[0].message
    return {
        "content": msg.content or "",
        "tool_calls": [
            {"id": tc.id, "name": tc.function.name, "args": json.loads(tc.function.arguments)}
            for tc in (msg.tool_calls or [])
        ],
    }


CALLERS = {
    "mistral": call_mistral,
    "claude": call_claude,
    "gemini": call_gemini,
    "openai": call_openai,
    "grok": call_grok,
}


def main():
    import argparse

    parser = argparse.ArgumentParser()
    parser.add_argument("--prompt-file", required=True)
    parser.add_argument("--max-turns", type=int, default=60)
    parser.add_argument("--time-limit", type=int, default=1800)
    args = parser.parse_args()

    provider = os.environ.get("LLM_PROVIDER", "mistral")
    if provider not in PROVIDERS:
        print(f"Unknown provider: {provider}", file=sys.stderr)
        sys.exit(1)

    cfg = PROVIDERS[provider]
    api_key = os.environ.get(cfg["key"], "")
    if not api_key:
        print(f"Missing {cfg['key']}", file=sys.stderr)
        sys.exit(1)

    model = os.environ.get("LLM_MODEL", cfg["model"])
    prompt = Path(args.prompt_file).read_text()
    caller = CALLERS[provider]

    messages = [{"role": "user", "content": prompt}]
    start = time.time()

    for turn in range(args.max_turns):
        if time.time() - start > args.time_limit:
            print("Time limit reached", file=sys.stderr)
            break

        print(f"--- Turn {turn + 1} ({provider}/{model}) ---")
        result = caller(messages, api_key, model)

        if result["content"]:
            print(result["content"])

        if not result["tool_calls"]:
            messages.append({"role": "assistant", "content": result["content"]})
            messages.append(
                {
                    "role": "user",
                    "content": "Continue or call 'done' when the task is complete.",
                }
            )
            continue

        messages.append(
            {
                "role": "assistant",
                "content": result["content"],
                "tool_calls": result["tool_calls"],
            }
        )

        for tc in result["tool_calls"]:
            print(f"  Tool: {tc['name']}({json.dumps(tc['args'])[:200]})")
            output = execute_tool(tc["name"], tc["args"])
            print(f"  Result: {output[:500]}")
            if tc["name"] == "done":
                print(f"Task complete: {tc['args'].get('summary', '')}")
                return
            messages.append(
                {
                    "role": "tool",
                    "tool_call_id": tc["id"],
                    "name": tc["name"],
                    "content": output,
                }
            )

    print("Max turns reached", file=sys.stderr)


if __name__ == "__main__":
    main()
