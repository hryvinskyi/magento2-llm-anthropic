# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] - 2026-12-15

### Added
- Conversations with tools for `hryvinskyi/magento2-llm` 1.1: the Anthropic Messages protocol answers `ConversationInterface` turns with `tool_use` and `tool_result` blocks.

### Changed
- Requires `hryvinskyi/magento2-llm` 1.1 or later in the 1.x series.

## [1.0.0] - 2026-11-30

### Added
- The `anthropic_messages` protocol for `hryvinskyi/magento2-llm`: the Messages API (version `2026-10-21`) with free text or JSON bound to a schema, through the core's transport, without a vendor SDK.
- The providers Anthropic (`https://api.anthropic.com/v1`, default model `claude-haiku-5-5`) and an Anthropic-compatible endpoint the merchant sets.
- A connection test that lists the models the key may use, page by page, and spends no tokens.
- The hosted provider's model catalogue with prices as of 2026-11-14, a stronger model setting and manual prices.
- Admin wording in `en_US` and 25 more locales, machine-translated.
