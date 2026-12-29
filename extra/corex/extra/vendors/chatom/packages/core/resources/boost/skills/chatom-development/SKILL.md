---
name: chatom-development
description: Integrate chatom into a Laravel application — install the package, make a model an Actor, create channels, add members, send and read messages, and diagnose a running setup. Use when code calls the Chatom facade or edits chatom configuration.
---

# Chatom development

## When to use this skill

Use it when an application embeds chatom: installing it, wiring a user model, sending or reading messages,
configuring spaces, or diagnosing a setup. For writing a plugin, use `chatom-plugin-development`.

## Install

1. `composer require axiomasoft/chatom`.
2. `php artisan chatom:install` publishes `config/chatom.php`, asks for the primary-key strategy (`uuid7`, `ulid` or
   `bigint`) and runs the migrations. The service provider `Chatom\ChatomServiceProvider` is auto-discovered.
3. `php artisan chatom:about` confirms what is installed; `php artisan chatom:doctor` reports problems.

## Make a model an actor

chatom owns no users table. Implement `Chatom\Actors\Contracts\Actor` on the model: `getChatomId()`,
`getChatomName()` and `getChatomAvatar()`. Application code refers to an actor with
`Chatom\Actors\Data\ActorRef::of('user', $user->getChatomId())`.

## Use the API

Go through the `Chatom\Facades\Chatom` facade with typed commands:

- `Chatom\Channels\Data\CreateChannel` creates a channel; the creator becomes its owner.
- `Chatom\Members\Data\AddMember` seats a member with a `Chatom\Members\Enums\MemberRole`.
- `Chatom\Messages\Data\SendMessage` sends a message; `Chatom\Messages\Data\MessageHistory` reads history with a
  cursor. Pass the cursor from the previous page's meta, never an offset.
- `Chatom\Reactions\Data\AddReaction` and `Chatom\Pins\Data\PinMessage` react and pin.

Every write is idempotent through its receipt key and runs authorization in core; do not check membership by hand
before calling it.

For interactive nodes, `POST messages/{message}/nodes/{instance}/actions/replay` accepts the original action body
and returns the current actor projection only for a matching committed receipt. It rechecks access and cannot start
a new action. The TypeScript SDK uses this when another update crosses an in-flight action. The response's optional
`event_id` identifies the committed action's shared event, or is null for an unchanged action; older servers may omit it.

## Spaces and configuration

Data is partitioned by space; the default space needs no setup. Declare more spaces by registering a
`Chatom\Spaces\ChatSpaceProvider`, and scaffold a space entity with `php artisan chatom:make-space`. Apply the
schema of extra spaces with `php artisan chatom:schema:sync` and `php artisan migrate`, then verify with
`php artisan chatom:schema:doctor`.

## Diagnose

- `php artisan chatom:about` lists packages, enabled and disabled plugins, spaces and the cache state.
- `php artisan chatom:doctor` is read-only and never prints secrets.
- A compile-time failure prints a counted list of problems, a `Fix:` line and a `Docs:` link to
  `docs/operations/errors.md`; fix the listed keys and run `php artisan chatom:optimize` again.

## Do not

- Import from an `Internal` namespace or write to a chatom table directly.
- Add behavior by editing core classes; contribute a plugin instead.
