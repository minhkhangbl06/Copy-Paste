(function (root) {
  'use strict';
  // Đổi URL này khi chạy backend trên máy hoặc cổng khác.
  root.STAFF_API_BASE_URL = root.STAFF_API_BASE_URL || 'http://127.0.0.1:8000/api';
})(typeof self !== 'undefined' ? self : this);
