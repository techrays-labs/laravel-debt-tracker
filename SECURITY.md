# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| 3.x     | ✅ Active — current release line |
| < 3.0   | ❌ No longer supported |

> **Note:** As of v3.0.0, the `2.x` line and all earlier versions have reached end of life. No bug fixes, security patches, or updates will be issued for them — see [UPGRADE.md](UPGRADE.md) to upgrade.

## Reporting a Vulnerability

**Please do not report security vulnerabilities through public GitHub issues.**

If you discover a security vulnerability in Laravel Debt Tracker, email us directly at:

**opensource@techrayslabs.com**

Please include:

- A description of the vulnerability
- Steps to reproduce
- Potential impact
- Your suggested fix (optional but appreciated)

We will acknowledge receipt within **48 hours** and aim to release a patch within **7 days** of confirmation.

We follow responsible disclosure — we ask that you do not publicly disclose the vulnerability until a fix has been released. We will credit you in the release notes if you wish.

## AI commands

`debt:explain` and `debt:fix` send PHP source code to the AI provider you configure, after asking. Their secret check is pattern matching and does not catch every secret; see [What is and is not sent](README.md#what-is-and-is-not-sent). A file that is sent although the rules there say it should not be is in scope.

## Scope

This package is a development tool (`require-dev`). It is not intended to be installed in production environments. Vulnerabilities that require an attacker to already have filesystem access to the development machine are considered out of scope.
