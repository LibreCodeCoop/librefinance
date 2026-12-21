<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Screens of module apps

A LibreFinance module app keeps its screens in its own repository and its
own script. Core keeps one application shell. It does not show iframes or
load remote code, and it lists a module screen only where the server lists
the module as enabled for the workspace. The module's PHP API decides every
read and write.

## 1. Add the script (PHP)

Listen to `OCA\LibreFinance\PublicAPI\LoadModuleScreensEvent`. It is
dispatched when the LibreFinance page loads. Add one script from your app's
`js/` folder:

```php
$context->registerEventListener(LoadModuleScreensEvent::class, ScreensListener::class);

// ScreensListener::handle()
if ($event instanceof LoadModuleScreensEvent) {
    $event->addScript('librefinance_example', 'librefinance_example-screens');
}
```

Core accepts the request only if all of these hold:

- the app id starts with `librefinance_`;
- the file name is plain (no path or URL);
- the app has not already added a script;
- the app is enabled for the user.

Core then loads the script after its own (`Util::addScript`), and Nextcloud
loads the app's translations with it. At most 20 apps can add a script.

## 2. Register the screens (browser)

The script may run before or after the shell starts:

```js
(window.OCA ??= {}).LibreFinance ??= {}
;(OCA.LibreFinance.moduleScreens ??= []).push({
  id: 'exampleScreen',            // [a-z][A-Za-z0-9]{2,40}, unique
  module: 'librefinance_example', // module id the server enables per workspace
  label: t('librefinance_example', 'Example'),
  group: 'financeTax',            // 'financeTax' (Manage > Finance and tax) or 'top'
  icon: 'fiscal',                 // a name of the shell's icon set
  keywords: 'words for the menu search',
  managerOnly: false,
  mount(element, context) {
    const app = createApp(ExampleScreen, { context })
    app.mount(element)
    return () => app.unmount()
  },
})
```

A screen may use the id of a static core menu entry only if that entry
belongs to the same module. This is how a screen moves out of core: the
module's screen takes the entry's place. A core screen id is refused.

The screen mounts its own Vue app, with its own Vue and `@nextcloud/vue`.
Core remounts the host whenever the workspace or the screen changes, and calls
the returned function to unmount.

## 3. The context

`context` is frozen and holds plain values only:

| Key | What it is |
|---|---|
| `spaceId`, `space` | the selected workspace: `{id, name, kind, role}` |
| `manager`, `writable` | the user's role in it, for showing actions (the server still checks) |
| `companies` | the workspace's companies, as core lists them |
| `request(route, method, data)` | calls `/apps/<module>/api/spaces/{spaceId}<route>`, with the request token and the selected financial context |
| `coreRequest(route, method, data)` | the same for core routes (`/apps/librefinance/api/spaces/{spaceId}<route>`) |
| `errorMessage(error)` | core's message for a failed call |
| `appRequest(app, route, method, data)` | calls `/apps/<app>/api/spaces/{spaceId}<route>` of another module app listed in the screen's `apps` (a connector such as a time tracker); any other app throws |
| `navigate(id, params)` | opens another screen of the shell; `navigate('payments', { paymentBatch: id })` opens a draft payment batch |
| `businessToday()` | today (`YYYY-MM-DD`) in the workspace calendar |
| `formatMoney(minor, currency)`, `formatDate(ymd)`, `formatInstant(seconds)` | core's formatting |
