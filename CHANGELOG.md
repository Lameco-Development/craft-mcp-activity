# Changelog

## [1.0.0](https://github.com/Lameco-Development/craft-mcp-activity/compare/0.1.0...1.0.0) (2026-12-24)


### Documentation

* describe versioning from 1.0.0 ([b439e72](https://github.com/Lameco-Development/craft-mcp-activity/commit/b439e7294f26c8b90534a35d27cb964c51628fc3))

## 0.1.0 (2026-12-02)


### Features

* collect elements changed during an MCP request ([0f15315](https://github.com/Lameco-Development/craft-mcp-activity/commit/0f15315cbcaceda75de44d9de8205f9948a10933))
* **cp:** compact entry sidebar panel with the latest 5 events ([aa9be84](https://github.com/Lameco-Development/craft-mcp-activity/commit/aa9be84fc248f34040695b889c2a8c20e93d46d0))
* **cp:** list nested elements under their owner on the call screen ([0446da2](https://github.com/Lameco-Development/craft-mcp-activity/commit/0446da27d3a54adefd59df4b21aae1737d3226e9))
* **cp:** mark the nav item, the sidebar panel and each event with Craft icons ([ce89efc](https://github.com/Lameco-Development/craft-mcp-activity/commit/ce89efc5e66a97b7694924d54e2e76401d7a5bbd))
* **cp:** merge consecutive identical sidebar events of a day into one row with a count (R42) ([ebae4df](https://github.com/Lameco-Development/craft-mcp-activity/commit/ebae4df92b6e385f4456da1c5d65ff8efeb725f7))
* **cp:** name the user in a plain link within one sentence with the action (R42) ([65f8339](https://github.com/Lameco-Development/craft-mcp-activity/commit/65f833960b425415f5567b09f7c524368cbe877e))
* **cp:** note once on the call screen that app names are self-reported ([4b6a91a](https://github.com/Lameco-Development/craft-mcp-activity/commit/4b6a91a6a4ecd4be5022dc5e246a317657ec48c3))
* **cp:** render the entry sidebar panel as a Craft block ([02c2f09](https://github.com/Lameco-Development/craft-mcp-activity/commit/02c2f09e4bc98b7280cb2c82250f69ac94393893))
* **cp:** show 'via {app} · draft/revision' on one small line, app cut at 30 characters (R42) ([abce802](https://github.com/Lameco-Development/craft-mcp-activity/commit/abce80204ca127c0dc424c794fa180ea22bbf15f))
* **cp:** show batch sharing and count a request once in the entry sidebar ([90beece](https://github.com/Lameco-Development/craft-mcp-activity/commit/90beecef2c6181e765b4001388f116ce56ea597c))
* **cp:** show MCP activity only while Craft's MCP server is enabled (R35) ([4ae826c](https://github.com/Lameco-Development/craft-mcp-activity/commit/4ae826c55b0e08c4bf439bae05c82bf8b20fa66c))
* **cp:** use Craft's own MCP robot icon for the nav item and sidebar heading ([3e18694](https://github.com/Lameco-Development/craft-mcp-activity/commit/3e18694fb0ea864f709d55a13251b393aa986133))
* **i18n:** add Dutch translations for every CP string ([b27d3a5](https://github.com/Lameco-Development/craft-mcp-activity/commit/b27d3a5db794e60b9bd2d8a9125a3f84dc80d469))
* log calls on Craft's authenticated MCP server ([ceb704c](https://github.com/Lameco-Development/craft-mcp-activity/commit/ceb704ccf84b408fe0d99d710e4bc117ee1c28e2))
* mark revisions of applied drafts as made via MCP ([5302c6d](https://github.com/Lameco-Development/craft-mcp-activity/commit/5302c6d3105457b2182f0ab2c0533996815d5d6c))
* parse logged MCP calls from a JSON-RPC exchange ([98e8bd7](https://github.com/Lameco-Development/craft-mcp-activity/commit/98e8bd732179b051775b9a0945c204efeb459323))
* resolve the app behind an MCP token ([00c670f](https://github.com/Lameco-Development/craft-mcp-activity/commit/00c670fa22b0c73fab8d14dc3a4b189bd1a697fc))
* show an entry's MCP activity in its sidebar ([322621c](https://github.com/Lameco-Development/craft-mcp-activity/commit/322621ca03405332ab8452c9eda27691b9a47c41))
* show MCP activity in the control panel ([73b0855](https://github.com/Lameco-Development/craft-mcp-activity/commit/73b08553a857d2b58d0f6fd0c8d3bc5e4756413d))
* store MCP calls and prune them on garbage collection ([6920424](https://github.com/Lameco-Development/craft-mcp-activity/commit/6920424692b08d30912b83caf992536cc1b0b118))
* summarize MCP arguments without content or secrets ([65a3bd7](https://github.com/Lameco-Development/craft-mcp-activity/commit/65a3bd7c6e2a30813f72714617b90ad598ad8f4c))


### Bug Fixes

* **cp:** attach only the ellipsis to the chunk before it and keep chunking the rest ([cdd8679](https://github.com/Lameco-Development/craft-mcp-activity/commit/cdd8679d436accb19dba8c78ea647060b181797b))
* **cp:** break long pieces between separators every 22 characters, never beside whitespace ([e2c6bdb](https://github.com/Lameco-Development/craft-mcp-activity/commit/e2c6bdb643b3913461c21379337869d51c3e6efa))
* **cp:** break only long runs, after separators, and keep the ellipsis attached ([27f32ed](https://github.com/Lameco-Development/craft-mcp-activity/commit/27f32eda37e7f192aa6c8838a63542b836dba5bd))
* **cp:** drop or cap the last row only when the call past the cap continues its run ([73cf8aa](https://github.com/Lameco-Development/craft-mcp-activity/commit/73cf8aaa3a70ab9b2d221f19a2e29bdd90d84758))
* **cp:** drop the draft or revision label when it cannot be linked ([89dee80](https://github.com/Lameco-Development/craft-mcp-activity/commit/89dee807cf89d345f418b5146a04393d12e657c4))
* **cp:** keep sidebar edits to one draft or revision on different sites in separate rows ([a5fa13f](https://github.com/Lameco-Development/craft-mcp-activity/commit/a5fa13f283319f3392cf2c984650936e6f83e4dc))
* **cp:** keep the action icon together with its text in the entry sidebar ([4ad0e4d](https://github.com/Lameco-Development/craft-mcp-activity/commit/4ad0e4dbf3f19d96650aa5df99f380b659504862))
* **cp:** let a long unbroken app name wrap inside the entry sidebar panel ([169f5a7](https://github.com/Lameco-Development/craft-mcp-activity/commit/169f5a768c9fb90a074b90921c925cfb155fcb34))
* **cp:** let long user and app names wrap at &lt;wbr&gt; breaks instead of an inline style ([78fbc8c](https://github.com/Lameco-Development/craft-mcp-activity/commit/78fbc8cbfb96f852aa698b858600317169e99169))
* **cp:** look at most 5 calls past the 100-call cap for one that continues the last run ([90498e4](https://github.com/Lameco-Development/craft-mcp-activity/commit/90498e46e56bf9e468f2fcce7b278bd8b0f50bfa))
* **cp:** one sidebar table with a heading row per day, so times align across days ([938103f](https://github.com/Lameco-Development/craft-mcp-activity/commit/938103f9d0a74089d1db9ebf0a5a09f3dd533fd3))
* **cp:** place the entry sidebar panel after other plugins' blocks ([e8b9324](https://github.com/Lameco-Development/craft-mcp-activity/commit/e8b93248c281efeb191f3446f243061b32e97ea9))
* **cp:** plain heading for the entry sidebar panel, like Craft's Status block ([a30e9be](https://github.com/Lameco-Development/craft-mcp-activity/commit/a30e9be98d972efa3d0d5f033641724f026506fd))
* **cp:** read at most 100 calls for a sidebar merge count, paged by id, and keep the count on its word's line (R43) ([bad1c37](https://github.com/Lameco-Development/craft-mcp-activity/commit/bad1c3721c888741d6c891e46607dd918d2bddad))
* **cp:** read one call past the cap and drop a cut-off trailing run ([adca289](https://github.com/Lameco-Development/craft-mcp-activity/commit/adca28913d67dce1677b6c7c392ec7d36530e726))
* **cp:** search the app name the list shows, not only the client label ([f982f91](https://github.com/Lameco-Development/craft-mcp-activity/commit/f982f9177faed3bd9bf203eff17c8ae134dbe8a0))
* **cp:** show an app called "0" and wrap long app names in the sidebar ([e0ab5bb](https://github.com/Lameco-Development/craft-mcp-activity/commit/e0ab5bb5dab8f7fc59f33d45534cbb67a56c1027))
* **cp:** show only type and ID for elements and users the viewer may not view ([885583c](https://github.com/Lameco-Development/craft-mcp-activity/commit/885583c10c2eb817a65d04b3586e8a9e2fadaf16))
* **cp:** stack each sidebar event so its chips and app label stay readable ([32c1885](https://github.com/Lameco-Development/craft-mcp-activity/commit/32c1885012663bede6581e4bf917123a75745d21))
* cut queries from quoted opaque URIs in error text ([18f259b](https://github.com/Lameco-Development/craft-mcp-activity/commit/18f259ba8f1848f2a41c1393fb403ef6d9361a67))
* **i18n:** show the plugin's missing-response messages in Dutch; follow Craft's Dutch wording ([9bc7dee](https://github.com/Lameco-Development/craft-mcp-activity/commit/9bc7dee8f4972f082ff83e958e9e96d7ba5c055a))
* ignore nested entries of applied drafts and scope the applied-draft note ([654a3da](https://github.com/Lameco-Development/craft-mcp-activity/commit/654a3dadb2d3b07c1fa5898d8e7030771502870c))
* keep garbage collection running when pruning MCP activity fails ([85b686d](https://github.com/Lameco-Development/craft-mcp-activity/commit/85b686d7d47b3c4cfabe86f27044aba87a49fafe))
* keep only real identifiers verbatim and never hash an empty encoding ([8347165](https://github.com/Lameco-Development/craft-mcp-activity/commit/834716533a9fdbb7496c61f1095156061e2ed76d))
* keep the search when filtering and correct draft, trashed and app display ([7a71978](https://github.com/Lameco-Development/craft-mcp-activity/commit/7a719789084718cdfebcc27c550b57636e1d4f79))
* label restored drafts and cap sidebar events with cached lookups ([bb24300](https://github.com/Lameco-Development/craft-mcp-activity/commit/bb24300aaa67e0113a15847d2f898c2dd63fcd11))
* log every MCP request even when its response is missing or unreadable ([d1d07a0](https://github.com/Lameco-Development/craft-mcp-activity/commit/d1d07a032efa5724412c1ac41bdc27c40230b44e))
* log only real authenticated MCP calls, including failed ones, without sensitive URI parts ([1e3f1c1](https://github.com/Lameco-Development/craft-mcp-activity/commit/1e3f1c15d6558ca279e455f67553ee0a2c088b9d))
* **log:** log only requests Craft authenticated with an MCP token ([af66f0e](https://github.com/Lameco-Development/craft-mcp-activity/commit/af66f0e55fc93c35e4e83267c91b7c384e95ed62))
* **log:** note an empty app label as plain "Via MCP" ([62b1b38](https://github.com/Lameco-Development/craft-mcp-activity/commit/62b1b384982a49bf70a58380737d68e421e058e3))
* **log:** read at most the 4 MiB the MCP server reads and skip larger bodies ([58e6c36](https://github.com/Lameco-Development/craft-mcp-activity/commit/58e6c36dbe5ce7f6eba009130e354780b9713d81))
* name the exception class in every MCP activity error log entry ([0d9c7fe](https://github.com/Lameco-Development/craft-mcp-activity/commit/0d9c7fe47b384511c6e46813a06f84cf8f76c24e))
* **privacy:** build the size-capped argument summary from re-keyed keys (R34) ([2885585](https://github.com/Lameco-Development/craft-mcp-activity/commit/28855857cd6edd414aad342e4926c501293891c7))
* **privacy:** refuse IP addresses as tool names and session IDs, redact them in resource URI paths (R34) ([421304d](https://github.com/Lameco-Development/craft-mcp-activity/commit/421304df8dcfdc18d8f8338698419f263a36f6e0))
* **privacy:** reject unsafe tool names, session IDs, argument keys and IP addresses before storing them ([902dd08](https://github.com/Lameco-Development/craft-mcp-activity/commit/902dd08b31a3d443e8fb8ab7f50f0314f1e91987))
* redact credentials in embedded and malformed URIs ([23f7045](https://github.com/Lameco-Development/craft-mcp-activity/commit/23f70454c6b6992120accc7f7ea946b7e5906fc3))
* refresh Craft's memoized multi-site flag after the element collector tests add a site ([b275781](https://github.com/Lameco-Development/craft-mcp-activity/commit/b275781fa69e76345acedd58817ed50fe89bd2d2))
* resolve no client without a bearer token and keep stored token names ([9f22388](https://github.com/Lameco-Development/craft-mcp-activity/commit/9f22388bb9e5d7fa8f538a7c1445a0a6798458da))
* skip all nested deletions of an applied draft and never reuse a stale apply marker ([41beaaa](https://github.com/Lameco-Development/craft-mcp-activity/commit/41beaaa913c2e5e5e671e001f1c4d93f66275ff5))
* store redacted arguments with a fixed marker ([c3a7f97](https://github.com/Lameco-Development/craft-mcp-activity/commit/c3a7f97a3e198bad32ddcf9e701948beeeb1e9fb))
* submit the live search value and treat app label "0" consistently ([fd2735a](https://github.com/Lameco-Development/craft-mcp-activity/commit/fd2735aa5ff7ec986ec72b78d2fdaaec5f323281))
* take a session's client name only from the same user ([1f6e348](https://github.com/Lameco-Development/craft-mcp-activity/commit/1f6e348d45f943c4ba9142926dbb07613c42f87a))
* tie the applied-draft note to the apply call that is running ([d667b33](https://github.com/Lameco-Development/craft-mcp-activity/commit/d667b334518cacb8f3cc7e24563b02ce391071d2))
* tighten identifier tokens and summarize custom field values ([22e5df1](https://github.com/Lameco-Development/craft-mcp-activity/commit/22e5df12d117eef8876679a9176327ae965ff290))
* use the raw HTTP method and sanitize full URIs before truncating errors ([b61d175](https://github.com/Lameco-Development/craft-mcp-activity/commit/b61d175423f7f29f1f6dd03fdb070904df92e2b5))


### Performance Improvements

* append SSE messages in place when parsing a response ([6b23086](https://github.com/Lameco-Development/craft-mcp-activity/commit/6b2308693d5d6e5cf2dcef50fc9c1bc8b15f63e2))
* **db:** index calls by session and user for the app name lookup ([9f54335](https://github.com/Lameco-Development/craft-mcp-activity/commit/9f5433517c32f466e256d7dc093a220c89cb6c12))


### Reverts

* **cp:** clock icon for the nav item again ([e5cb1b4](https://github.com/Lameco-Development/craft-mcp-activity/commit/e5cb1b404aaa5d3d1ad74db0a37db11e281f403e))
* **cp:** use the clock icon again for the entry sidebar panel heading ([2d50183](https://github.com/Lameco-Development/craft-mcp-activity/commit/2d5018337c6cbd5483d654e2746a3dc7f06a7336))


### Miscellaneous Chores

* release under the MIT licence ([6992e1b](https://github.com/Lameco-Development/craft-mcp-activity/commit/6992e1b0107a5dec61ae4c964386b6032bf0b8db))
* start lameco/craft-mcp-activity ([23e9280](https://github.com/Lameco-Development/craft-mcp-activity/commit/23e92807d6254e2571b166d16a44b2075cee1bbe))
