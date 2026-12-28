import re

_PATTERNS = [
    (re.compile(r"-----BEGIN [^-]*PRIVATE KEY-----.*?(?:-----END [^-]*PRIVATE KEY-----|\Z)", re.S), "[KUNCI DISENSOR]"),
    (re.compile(r"(?i)((?:pass(?:word|phrase|wd)?|secret|token|api[_-]?key|authorization)[\"']?\s*[=:]\s*)"
                r"(\"[^\"]*\"|'[^']*'|(?:Bearer|Basic)\s+\S+|\S+)"), r"\1[DISENSOR]"),
]


def redact(text, secrets=()):
    text = str(text or "")
    for s in secrets:
        if s and len(s) >= 4:
            text = text.replace(s, "[DISENSOR]")
    for rx, rep in _PATTERNS:
        text = rx.sub(rep, text)
    return text
