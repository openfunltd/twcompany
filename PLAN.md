# PLAN.md — twcompany（台灣公司資料）專案架構與開發歷程

> 給 AI Agent 快速認識這個 repo 的說明文件。內容基於程式碼閱讀與 git log 整理（撰寫於 2026-12-21，對應 commit `bb4237a`）。
> 標示「推測」的段落是只讀程式碼得出的判斷，沒有對資料庫或線上服務實際驗證過。

## 這是什麼專案

`twcompany` 是 [台灣公司資料](https://company.g0v.ronny.tw/) 網站與 API 的程式碼（g0v 公民科技社群相關專案，作者 Ronny Wang，2013 年開始）。
它把**經濟部商業司**的公司／商業／分公司登記資料，加上**財政部**的營業稅籍登記資料，以統一編號為主鍵存進 MySQL，
保留每個欄位的變動歷史，再用 Elasticsearch 提供名稱／人名／地址搜尋，並定期把整包資料匯出到 S3 供下載。

整體資料流有「每月」和「每日」兩條更新路徑，最後都匯到同一組資料表：

```
【每月】商業司異動清冊（serv.gcis.nat.gov.tw，PDF）
    │  Crawler::crawlerMonth() / crawlerBussiness()：抓各登記機關的 設立／變更／解散 PDF，
    │  用 pdftotext 轉文字後抽出所有 8 碼統編（商業登記另外記下所屬縣市）
    ▼
scripts/crawler.php company|bussiness YYY MM ── 統編清單寫到當下目錄的 ids 檔，逐筆更新

【每日】財政部稅籍登記全量檔（eip.fia.gov.tw/data/BGMOPEN1.zip，CSV）
    │  scripts/update-tax.php：與 fia_unit_data 逐欄比對，找出有新增／變動的統編
    ▼
    依「組織別名稱」分流：獨資／合夥 → 商業、含「分公司」→ 分公司、其他／合作社 → 跳過、其餘 → 公司

        ▼（兩條路徑都呼叫同一組函式）
Updater2::update() / updateBussiness() / updateBranch()
    │  呼叫 data.gcis.nat.gov.tw 開放資料 API，組成「中文欄位名 → 值」的物件
    ▼
UnitRow::updateData()   ── 與 unit_data 現值比對，寫入 unit_data，差異寫進 unitchangelog
    ▼
UnitRow::updateSearch() ── 寫進 Elasticsearch 的 company index，並重建該統編在 name_map index 的名稱對照
    ▼
ApiController / IndexController ── 明細讀 MySQL，搜尋打 Elasticsearch

【不定期】scripts/dump*.php ── 把 MySQL 資料打包上傳到 S3（s3://ronnywang-twcompany/）
```

資料庫分工：
- **MySQL**：權威資料源。經濟部資料（`unit` / `unit_data` / `unitchangelog` / `columngroup`）與財政部資料（`fia_unit_data` / `fia_unitchangelog` / `fia_columngroup`）各一組，用 `Pix_Table` 存取。
- **Elasticsearch**：搜尋索引。`company`（每個統編一份文件，供名稱／人名／地址／母公司搜尋）與 `name_map`（名稱 → 統編的精確比對，含歷史名稱，供批次查詢）。API 只拿 ES 回傳的統編，明細一律回 MySQL 讀。

## 目錄結構

```
index.php                # 前端控制器；自訂 dispatcher 處理 /id/{統編}、/fund/、/branch/、/name/、/swagger.json、/skill.md
.htaccess                # 除 robots.txt 外全部導到 index.php
robots.txt               # 不給搜尋引擎 index
webdata/
  config.php             # 環境變數（DB/ES/S3 帳密），已被 .gitignore，不會進 git
  config.sample.php      # config.php 的範本
  init.inc.php           # 共用 bootstrap：載入 pixframework、設定 include path、連 MySQL、設定 API 用量 log 路徑
  prompt.php             # 互動式 PHP shell（Pix_Prompt），加 -d 會印出 SQL
  swagger.json           # 由 ApiController 的 swagger-php 註解產生的 OpenAPI 文件，由 /swagger.json 提供
  skill.md               # 給 AI agent 用的 API 使用說明（端點/參數/回傳格式/眉角），由 /skill.md 提供
  controllers/
    ApiController.php    # 對外 JSON/JSONP API（/api/*），含大量 swagger-php 註解
    IndexController.php  # 網頁前台：首頁、/id/{統編}、搜尋、changelog、欄位說明、swagger 頁、批次搜尋
    ToolController.php   # /tool/bulkbizquery 工具頁（邏輯都在 view 裡）
    ErrorController.php
  models/
    Unit.php             # unit 表 + UnitRow：getData() / updateData() / updateSearch() / name() 等核心邏輯
    UnitData.php         # unit_data 表：EAV 結構，主鍵 (id, column_id)，value 存 JSON
    UnitChangeLog.php    # unitchangelog 表：主鍵 (id, updated_at, column_id)，存 old_value / new_value
    ColumnGroup.php      # columngroup 表：欄位名稱 <-> column_id；getColumnId() 遇到新名稱會自動新增
    FIAUnitData.php / FIAUnitChangeLog.php / FIAColumnGroup.php   # 財政部資料的同一套結構
    KeyValue.php         # key_value 表：目前只有 data_update（最近更新日, 當日更新筆數）
    Updater2.php         # 現行更新器：呼叫政府開放資料 API；同檔還留著舊的 findbiz HTML 解析函式
    Updater.php          # 更舊的爬蟲更新器（2019 年以前的商業司網站），只剩幾支一次性 script 還引用
    Crawler.php          # 抓每月異動清冊 PDF，抽出統編清單
    Elastic.php          # 簡易 Elasticsearch client（bulk upsert、建立／刪除 index）
    SearchLib.php        # 各種搜尋查詢（名稱、人名、法人股東、地址、母公司、批次名稱）
    OpenFunAPIHelper.php # 歐噴各 API 共用的 token 資訊讀取與用量 log（逐字複製的共用檔）
    S3Lib.php            # 上傳 S3 與產生目錄 index
    CNS2UTF8.php / Big52003.php   # 舊爬蟲用的罕見字編碼轉換
    UnitLocation.php     # PostGIS 的 unit_location 表（PGSQL_DATABASE_URL），目前沒有任何程式引用
  scripts/               # 命令列腳本（cron / 手動執行），見下方「腳本」
  maps/
    agency.csv           # 商業登記機關代碼 <-> 名稱（22 筆），Updater2 查商業登記 API 必需（尚未進版控）
    rare-word.csv        # 通用字對照（例如 匯/滙、達/逹），丟進搜尋引擎前統一成同一字
    cns2unicode/ big5-2003/   # 舊爬蟲用的編碼對照表
    issue4               # 分公司統編與總公司相同的外國公司清單
  stdlibs/pixframework/  # 內嵌的 PHP MVC 框架（Pix_Table / Pix_Controller / Pix_Loader...），第三方 vendored 程式碼
  views/                 # 前台頁面模板（.phtml），前台仍在這個 repo 裡
```

`scripts/` 下的腳本多半把執行期檔案寫在**當下目錄**（`ids`、`crawl.log`、`change.log`、`bgmopen1.csv`、`error.data`），這些都不在版控裡，執行時要注意 cwd。

## 技術棧

- **語言／框架**：純 PHP + 內嵌的 `pixframework`（`Pix_Table` 當 ORM，`Pix_Controller` 當路由）。沒有用 Composer。程式裡已用到 `??`、短陣列解構與型別宣告，需要 PHP 7.1 以上。
- **資料庫**：MySQL，由 `MYSQL_DATABASE_URL` 連線（`init.inc.php` 只接受 `mysql://` 格式）。
- **搜尋引擎**：Elasticsearch，用原生 curl 呼叫 REST API。index 名稱是 `ELASTIC_PREFIX` + `company` / `name_map`，mapping 定義在 `scripts/init-elastic.php`（中文欄位用 `cjk` analyzer）。
- **資料來源**：
  - 商業司異動清冊 PDF（`serv.gcis.nat.gov.tw`），需要系統有 `pdftotext`。
  - 經濟部商工行政開放資料 API（`data.gcis.nat.gov.tw/od/data/api/{UUID}`，OData 風格的 `$filter`）。
  - 財政部稅籍登記 `BGMOPEN1.zip`，需要系統有 `wget`、`unzip`。
- **對外 API**：手刻 REST，支援 JSONP（`callback` 參數），`Access-Control-Allow-Origin: *`。API 文件掛在 `/index/swagger`。
- **用量控管**：`OpenFunAPIHelper`。token 驗證由前面的 nginx gateway 負責，結果以 Base64URL 放進 `X-Token-Info` header；PHP 端只讀這個 header，沒帶 token 一律當訪客放行。`apiDone()` 把每次請求寫成 JSONL，路徑寫死在 `init.inc.php`（`/srv/data/company.g0v.ronny.tw/usage`）。各 action 以 `service => 'company-api'` 呼叫 `checkUsage()`；token 的使用者當日超過資料筆數上限時，`checkUsage()` 會直接回 429。
- **匯出**：S3 bucket `ronnywang-twcompany`，對外是靜態網站。

## 環境設定（config.php，不進 git）

`webdata/config.php` 透過 `putenv()` 設定以下變數（實際數值為機密，不應寫入程式碼或文件）：
- `DATABASE_URL` / `MYSQL_DATABASE_URL`（MySQL 連線字串）
- `S3_KEY` / `S3_SECRET`（上傳打包檔）
- `ELASTIC_URL` / `ELASTIC_USER` / `ELASTIC_PASSWORD` / `ELASTIC_PREFIX`
- `VERIFY_TOKEN_SECRET`（選用；設了才會信任 portal MCP 轉送請求的 `X-Internal-Secret` / `X-OpenFun-Client-IP`，usage log 記呼叫端 IP 並標 `via=portal-mcp`）
- `API_COUNTER_DATABASE_URL`（舊版 `OpenFunAPIHelper` 用的，現行版本已不讀）

程式另外會讀但 config 範本沒列的：`PROXY_URL`（爬蟲代理，選用）、`SKIP_RAREWORD`（搜尋時不做通用字轉換）、`nomask`（`dump.php` 用，見「版本控制狀態」）。

## 核心資料模型

- **Unit**（`unit` 表，主鍵 `id` = 統一編號的整數值）：`type` 表示種類，`updated_at` 是最後一次資料有變動的時間。
  - type：`1` 公司、`2` 商業登記、`3` 分公司、`4` 教育部（學校）、`99` 未知來源。`Unit.php` 裡的註解把 3 寫成「工廠登記」，實際程式一律當分公司用。
  - 統編在 DB 是整數，對外顯示要補零成 8 碼，用 `$unit->id()`；`Unit::find()` 要傳 `intval()` 過的值。
- **UnitData**（`unit_data` 表）：EAV，一個統編的一個欄位一列，`value` 是 JSON 字串。欄位名稱是中文（`公司名稱`、`董監事名單`…），對應的 `column_id` 記在 `columngroup`。
  - `column_id` 是 **tinyint**，而且 `ColumnGroup::getColumnId()` 遇到沒看過的欄位名稱會自動新增一列。亂加新欄位名稱會消耗有限的 id 空間。
  - 程式多處把 `column_id` 寫死（`2` 公司名稱、`33` 商業名稱、`48` 分公司名稱、`50` 總(本)公司統一編號、`5` 代表人、`34` 負責人、`6`/`17`/`21`/`38` 各種地址…），這些數字是正式資料庫 `columngroup` 的實際 id，重建資料庫時順序不同就會壞。
- **UnitChangeLog**（`unitchangelog` 表）：`updateData()` 每次發現欄位新增／修改／刪除就寫一列，`old_value` 或 `new_value` 為空字串分別代表新增與刪除。
- **財政部那一組**（`fia_*`）：結構相同，但更新邏輯全寫在 `scripts/update-tax.php` 裡，不經過 `updateData()`。`UnitRow::getData()` 會把財政部資料放在回傳物件的 `財政部` 屬性下。
- **日期**一律轉成西元並結構化成 `{year, month, day}`；金額保留千分位逗號的字串（商業登記的 `出資額(元)` 例外，不加逗號）。

`UnitRow::updateData($data)` 是「整份覆蓋」語意：**傳入的物件裡沒有的欄位會被當成刪除**，並寫一筆 changelog。所以更新器產出的欄位集合一變，就會在歷史記錄裡留下大量異動。

## 更新器邏輯（webdata/models/Updater2.php）

這是目前最需要小心維護的部分。2026-05 起，三種單位都改成呼叫經濟部商工行政開放資料 API：

| 對象 | 函式 | API（UUID 前 8 碼） | 查詢條件 |
|---|---|---|---|
| 公司 | `parseAPICompany()` | `5F64D864` 基本資料、`236EE382` 所營事業、`4E5F7653` 董監事 | `Business_Accounting_NO eq {統編}` |
| 分公司 | `parseAPIBranch()` | `FDB8D2C8`（用**總公司**統編查，一次回傳所有分公司） | `Business_Accounting_NO eq {總公司統編}` |
| 商業 | `parseAPIBussiness()` | `7E6AFA72` 基本資料、`F570BC9A` 營業項目 | `President_No eq {統編} and Agency eq {機關代碼}` |

- **商業登記一定要帶登記機關代碼**。`findAgencyCode()` 的順序是：呼叫端給的縣市 → DB 裡既有的 `登記機關` → 逐一嘗試全部機關（每次 sleep 1 秒）。縣市名稱取登記機關名稱前 3 字（「福建省」開頭取第 4–6 字），並把「台」正規化成「臺」。對照表是 `maps/agency.csv`。
- **分公司要知道總公司統編**才能查：`updateBranch()` 先用呼叫端給的 `$parent_id`，沒有就查 DB 既有的 `總(本)公司統一編號`，兩者都沒有就放棄。
- `update()`（公司）會順便把該公司所有分公司都更新一輪。分公司統編等於總公司統編時（外國公司常見），不另建分公司，而是把 `分公司名稱` 併進總公司那一筆。
- `http()` 最多重試 10 次；回應內容出現「非常態介接次數」就丟例外中止（API 有呼叫次數限制）。

**API 與舊爬蟲的欄位落差**：API 回傳的欄位比 findbiz 網頁少。`parseAPICompany()` 把 `經理人名單` 固定設成空陣列，`董監事名單` 的 `所代表法人` 只有名稱、統編固定填 `0`，舊爬蟲抓得到的其他欄位（例如章程所訂外文公司名稱、股權相關欄位）則完全不產出。搭配上面 `updateData()` 的整份覆蓋語意，公司被 API 更新過一次後，這些欄位就被清空或刪除（2026-12 從線上 `/api/show/22099131?with_changelog=1` 確認：`股權狀況`、`章程所訂外文公司名稱` 等欄位已消失並留下 changelog，`公司狀況` 也改名成 `登記現況`）。動這段前建議先用 `scripts/verify-api.php` 看實際差異。

同一個檔案上半部還留著 findbiz HTML 時代的函式（`parseFile()`、`parseBranchFile()`、`parseBussinessFile()`、`getCURL()`、`searchBranch()`），現行流程已不呼叫。

## 腳本（webdata/scripts/）

定期執行：
- `crawler.php company|bussiness YYY MM`：每月更新，年份是**民國年**。清單存到 `ids`，中斷後用 `company-continue {統編}` / `bussiness-continue {統編}` 從指定統編接續。
- `update-tax.php [檔名]`：每日更新。不給檔名就自己下載；下載後 md5 沒變會直接結束。CSV 表頭與預期不符會丟例外（財政部改過很多次格式）。
- `dump.php`、`dump-index.php`、`dump-gcis-history.php`、`dump-tax.php`：匯出到 S3。`dump.php` 會把人名遮蔽成「首字 + `_` + 尾字」。

初始化與重建：
- `init-db.php`（建 MySQL 資料表）、`init-elastic.php`（**先刪再建** `company` 與 `name_map` 兩個 index）、`import-data.php`（從 S3 打包檔匯入）。
- `full-update-search-company.php`、`full-update-search-name_map.php`：整批重建搜尋索引。

其他多半是特定事件的一次性修補（`fix-201910-name.php`、`import-tax-*.php`、`reindex_*.php`、`crawler-school.php`），其中 `import-keyword.php` 還在呼叫舊的 `Updater`，應該已經不能用。

## 對外 API 與頁面

- API：`/api/show/{統編}`（可加 `with_changelog`）、`/api/search?q=`（`q` 前綴 `address:` 改搜地址）、`/api/name?q=`（人名）、`/api/fund?q=`（法人股東）、`/api/branch?q=`（母公司統編）、`/api/bulkquery?ids=`（分號分隔，上限 10000）、`/api/bulksearch?names=`（逗號分隔，查 `name_map`）。
- 查不到 `unit` 的統編仍會回傳只有 `財政部` 的資料。
- 搜尋每頁固定 10 筆；名稱搜尋預設排除分公司（用「有沒有 `分公司狀況` 欄位」判斷）。
- 網頁：`/id/{統編}`、`/name/{人名}`、`/fund/{法人}`、`/branch/{統編}`、`/index/changelog/{統編}`、`/index/bulksearch`、`/tool/bulkbizquery`。

## 開發歷程 / 重大 Milestone

只列重大轉折，細節請看 `git log`（共 431 個 commit）。

- **2013-01~02**：專案建立。EAV 資料模型、爬蟲、`updateData()` 變動記錄、Elasticsearch 搜尋與 API 都在這兩個月成形；同時處理罕見字（CNS11643、Big5-2003）。
- **2013-08**：網頁加上 changelog 顯示。
- **2014-12**：加入通用字對照（`rare-word.csv`），搜尋時把異體字視為同一字。
- **2016-02**：匯出檔從 Dropbox 改放 S3。
- **2016-03~08**：納入財政部稅籍資料（`fia_*`），之後多次因應財政部改格式；加入分公司搜尋、地址搜尋、`name_map` 批次名稱查詢。
- **2018**：商業司網站多次搬遷（改 https、搬到 `serv.gcis`），爬蟲跟著改；加入 `KeyValue` 記錄最近更新時間。
- **2019-10**：商業司改版成 `findbiz.nat.gov.tw`，新增 `Updater2` 取代 `Updater`。
- **2020-06**：移除 Dropbox，補上 `config.sample.php`、`init-db.php`、`import-data.php` 讓別人能自行架設。
- **2023-02**：匯出檔開始遮蔽姓名。
- **2023-07~10**：改用新版 Elasticsearch（新增 `Elastic.php`）；用 swagger-php 維護 API 文件。
- **2025-05**：加入 `OpenFunAPIHelper`，API 納入歐噴公司共用的用量統計。
- **2026-05**：`Updater2` 從爬 findbiz 網頁改成呼叫政府開放資料 API；`update-tax.php` 依組織別分流，並把縣市、總公司統編傳給更新器。
- **2026-11**：`OpenFunAPIHelper` 換成 nginx gateway token 驗證版本。
- **2026-12**：`checkUsage()` 改用 `service => 'company-api'` 並補上 `apiDone()` 的 `count`；`OpenFunAPIHelper` 同步 pcc 版本（portal MCP 轉送 IP、每日筆數上限 429）。

**觀察到的整體趨勢**：這是長期維運型的資料專案，十幾年來的心力大多花在「資料來源改版」——商業司網站換了至少三代，財政部 CSV 格式也改過多次。2026-05 改用官方 API 後擺脫了驗證碼與防爬蟲，代價是欄位變少，以及多了登記機關代碼、總公司統編這兩個查詢前提。API 與前台本身相對穩定。

## 版本控制狀態

截至 2026-12-21（`PLAN.md` 與 `webdata/skill.md` 初版 commit 當下），工作目錄還有未 commit 的修改：

- `models/Crawler.php`：商業清冊回傳的地區名稱改成正規化後的縣市。
- `models/Updater2.php`：指定了縣市卻找不到對應機關時直接跳過，不再往下 fallback。
- `scripts/dump.php`：新增 `nomask` 環境變數，設了就不遮蔽姓名，且改寫到 `/tmp/dump-twcompany/` 而不上傳 S3。**這是內部用途，產出的檔案含完整姓名，不能當公開打包檔**。
- `stdlibs/pixframework/.../MysqlCommon.php`：把非 scalar 欄位值的 warning 註解掉（改的是 vendored 程式碼）。

未追蹤的檔案：
- `webdata/maps/agency.csv`：**現行程式必需**，沒有它商業登記更新會失敗，應該進版控。
- `webdata/scripts/verify-api.php`：比對 API 解析結果與 DB 現值的驗證工具，值得保留。
- `webdata/cc.govapi.tw/`：另一個獨立的 git repo（地方議會開放資料 API），與本專案無關，不要 `git add`。
- 一次性腳本（`fix-bussiness-name.php`、`fix-foreign-name.php`、`reindex_branchname.php`、`reindex_china.php`、`dump-name.php`、`get-name-history.php`）與執行期產物（`ids`、`crawl.log`、`change.log`、`bgmopen1.csv`、`error.data`、`has_child.json`、`parent_names.json`、`verify-ids.txt`、`webdata/tmp`）。

`.gitignore` 只排除 `config.php`、vim swap 檔和 `nbproject`，上面這些執行期產物都沒被排除。

其他要注意的狀況：
- 有兩個 remote：`origin`（GitHub `ronnywang/twcompany`）與 `middle2`（舊的部署平台）。`middle2/master` 停在 2025-05 的 `19c27a4`。git 歷史裡 2013–2016 有不少成對的重複 commit，是當年 `master` / `middle2` 兩個分支來回合併留下的，屬正常現象。
- `README.md` 的說明還停在爬蟲時代，沒提到政府 API 與 `agency.csv`；裡面提到的 `webdata/models/elastic/company.json` 已不存在（mapping 現在在 `init-elastic.php`）。

## 已知問題（讀程式碼發現，尚未處理）

- **`update-tax.php` 第 226 行用到的 `$now` 在第 245 行才賦值**，所以逐筆更新那段寫進 `fia_unitchangelog` 的 `updated_at` 應該是空值。
- **`alive_only` 搜尋條件靠的是搜尋索引裡的舊欄位**（推測）：`SearchLib::searchCompaniesByName()` 用 `公司狀況` / `現況` 過濾，但 API 更新器寫入的欄位叫 `登記現況`。線上實測目前仍查得到既有公司，應該是因為 `Elastic::dbBulkInsert()` 用 partial update（`doc_as_upsert`），ES 文件裡被刪掉的舊欄位不會消失。後果是 2026-05 之後才設立的公司可能被 `alive_only` 漏掉，之後才解散的可能還留著。
- **ES 文件不會移除已刪除的欄位**：同上，`updateSearch()` 是 partial update，MySQL 裡刪掉的欄位在 `company` index 仍保留舊值，只有整批重建索引才會清掉。
- **搜尋翻頁超過第 1000 頁會回 200 與空內容**：ES 的 `from + size` 上限是 10000，錯誤沒有被處理；`found` 也因為沒設 `track_total_hits` 而封頂在 10000。
- `Crawler::crawlerMonth()` 的網址用了 `${var}` 字串插值，PHP 8.2 起會有 deprecation 警告。

## 給接手 Agent 的建議

- **不要把 `config.php` 內的帳密寫進任何文件或 commit**。`git add` 時逐檔指定，不要用 `git add -A`，工作目錄裡有太多不該進版控的東西。
- **`init-elastic.php` 會刪掉整個搜尋索引**，`crawler.php`、`update-tax.php`、`dump*.php` 會直接寫正式資料庫或上傳 S3。這台機器的 `config.php` 連的是什麼環境要先確認，不要為了「測試一下」就跑這些腳本。只想看 API 回什麼，用 `verify-api.php {統編}`，它只讀不寫。
- 改 `Updater2` 的欄位產出前，先想清楚 `updateData()` 的整份覆蓋語意：少產出一個欄位，等於對所有被更新到的統編各寫一筆「刪除」的 changelog，而且這些歷史記錄是對外公開的，寫進去就很難收回。
- 欄位名稱是對外 API 的一部分（回傳的 JSON key 就是中文欄位名），改名等於破壞相容性；新增欄位名稱也要顧慮 `column_id` 是 tinyint。
- 經濟部 API 有呼叫次數限制，測試時一次只查少量統編，不要寫迴圈大量打。
- 人名是敏感資料：公開的打包檔必須遮蔽姓名，不要讓 `nomask` 的產出流到 S3 或其他公開位置。
- 新增或修改 API 端點／參數時，同步更新 swagger 註解並重新產生 `webdata/swagger.json`，也要更新 `webdata/skill.md`，讓給 AI agent 的說明不會跟實際 API 脫節。歐噴資料庫入口（data.openfun.tw，slug `tw.openfun~api~company`）的 skill.md 會直接 proxy 這一份，所以這裡就是唯一的版本，改了就是對外生效。
- `OpenFunAPIHelper.php` 是跨專案逐字複製的共用檔，不要在這裡單獨改；要改應該各專案一起同步。
