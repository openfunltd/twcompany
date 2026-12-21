<?php

putenv('DATABASE_URL=mysql://user:pass@ip/database');

// for upload to s3
putenv('S3_KEY=');
putenv('S3_SECRET=');

putenv('MYSQL_DATABASE_URL=' . getenv('DATABASE_URL'));

putenv('ELASTIC_USER=');
putenv('ELASTIC_PASSWORD=');
putenv('ELASTIC_PREFIX=');
putenv('VERIFY_TOKEN_SECRET='); // 與 portal 共用的 secret，用來驗證 portal MCP 轉送的請求（選用）
putenv('ELASTIC_URL=https://localhost:9200');
