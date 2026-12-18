
window._ = require('lodash');

/**
 * We'll load jQuery and the Bootstrap jQuery plugin which provides support
 * for JavaScript based Bootstrap features such as modals and tabs. This
 * code may be modified to fit the specific needs of your application.
 */

try {
    window.$ = window.jQuery = require('jquery');

    //require('bootstrap-sass');
} catch (e) {}

window.moment = require('moment');
// zone data for 1970-2030 only (the full set is ~6x larger)
require('moment-timezone/builds/moment-timezone-with-data-1970-2030');

window.Highcharts = require('highcharts');
// Load module after Highcharts is loaded
require('highcharts/modules/exporting')(Highcharts);

// Chart theme (mirrors the tokens in resources/sass/_modern.scss) — every report/dashboard chart goes through the
// ConsoleTVs\Charts Highcharts driver (vendor/consoletvs/charts/src/Views/highcharts/*),
// which just calls `new Highcharts.Chart({...})` with no color options set, so
// Highcharts.setOptions() here is the one place that reaches all of them.
Highcharts.setOptions({
    colors: ['#e56828', '#1f7fc4', '#12895a', '#a16207', '#8b5cf6', '#ca5333'],
    chart: {
        style: { fontFamily: "'Plus Jakarta Sans', 'IBM Plex Sans Arabic', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif" },
        backgroundColor: 'transparent',
    },
    title: { style: { color: '#1d1e22', fontWeight: '700' } },
    xAxis: {
        lineColor: '#e2e2e4',
        tickColor: '#e2e2e4',
        labels: { style: { color: '#6f717a', fontSize: '12px' } },
        title: { style: { color: '#565861' } },
    },
    yAxis: {
        gridLineColor: '#ebebec',
        labels: { style: { color: '#6f717a', fontSize: '12px' } },
        // Highcharts' default axis title is the English word "Values".
        title: { text: null, style: { color: '#565861' } },
    },
    plotOptions: { series: { lineWidth: 2.5, marker: { radius: 3 } } },
    legend: { itemStyle: { color: '#2b2c31', fontWeight: '600' }, itemHoverStyle: { color: '#c84b16' } },
    credits: { enabled: false },
});

//import all the 3rd party libraries
window.Ladda = require('ladda');
require('icheck/icheck.min.js');
window.PerfectScrollbar = require('perfect-scrollbar').default;
window.screenfull = require('screenfull');

import jkanban from 'jkanban/dist/jkanban.min.js';
// TinyMCE (~1.2MB, a third of all the JS) is public/js/tinymce.js, loaded the
// first time an editor opens (product description, invoice header/footer,
// notification and note bodies). Until then window.tinymce is this stand-in:
// init() queues the editor and loads the real one, which replaces the
// stand-in and picks up the queued editors and defaults.
(function () {
    // this file runs inside public/js/vendor.js: tinymce.js sits next to it
    var script = (document.currentScript && document.currentScript.src) || '';
    var dir = script.indexOf('/js/') !== -1
        ? script.replace(/\/[^\/]*$/, '')
        : (window.base_path || '') + '/js';
    var src = dir + '/tinymce.js' + (script.match(/\?.*$/) || [''])[0];
    var queued = [];
    var defaults = {};
    var loading = false;

    function load() {
        if (loading) {
            return;
        }
        loading = true;
        var tag = document.createElement('script');
        tag.src = src;
        tag.onload = function () {
            var real = window.tinymce;
            if (!real || real === stub) {
                return;
            }
            real.overrideDefaults(defaults);
            queued.forEach(function (settings) {
                real.init(settings);
            });
            queued = [];
        };
        tag.onerror = function () {
            loading = false; // the next editor tries again
            window.tinymce = window.tinyMCE = stub;
        };
        document.head.appendChild(tag);
    }

    var stub = {
        // TinyMCE reads these from an existing window.tinymce when it loads:
        // where its skins/ and icons/ are, and to use their .min files
        base: dir,
        suffix: '.min',
        activeEditor: null,
        editors: [],
        // TinyMCE replaces, not merges, its defaults on each call; merge here
        // so the dark-theme skin doesn't drop the plugin/toolbar defaults.
        overrideDefaults: function (settings) {
            Object.assign(defaults, settings);
        },
        init: function (settings) {
            queued.push(settings);
            load();
            return Promise.resolve([]);
        },
        remove: function (selector) {
            queued = queued.filter(function (settings) {
                return settings.selector !== selector;
            });
        },
        triggerSave: function () {},
        get: function () {
            return null;
        },
    };
    window.tinymce = window.tinyMCE = stub;
})();

window.PatternLock = require('patternlock/dist/patternlock.min.js');

window.Tagify = require('@yaireo/tagify/dist/tagify.min.js');
/**
 * We'll load the axios HTTP library which allows us to easily issue requests
 * to our Laravel back-end. This library automatically handles sending the
 * CSRF token as a header based on the value of the "XSRF" token cookie.
 */

window.axios = require('axios');

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

/**
 * Next we will register the CSRF Token as a common header with Axios so that
 * all outgoing HTTP requests automatically have it attached. This is just
 * a simple convenience so we don't have to attach every token manually.
 */

let token = document.head.querySelector('meta[name="csrf-token"]');

if (token) {
    window.axios.defaults.headers.common['X-CSRF-TOKEN'] = token.content;
} else {
    console.error('CSRF token not found: https://laravel.com/docs/csrf#csrf-x-csrf-token');
}

/**
 * Echo exposes an expressive API for subscribing to channels and listening
 * for events that are broadcast by Laravel. Echo and event broadcasting
 * allows your team to easily build robust real-time web applications.
 */

import Echo from 'laravel-echo'

window.Pusher = require('pusher-js');

//if pusher enabled initialize push notification
if (typeof APP != 'undefined' && APP.PUSHER_ENABLED) {

    window.Echo = new Echo({
    	authEndpoint: base_path + '/broadcasting/auth',
        broadcaster: 'pusher',
        key: APP.PUSHER_APP_KEY,
        cluster: APP.PUSHER_APP_CLUSTER,
      	forceTLS: true
    });

    //if notification permission is not granted then request for permission
    if (Notification.permission !== 'denied' || Notification.permission === "default") {
    	Notification.requestPermission();
    }

    window.Echo.private('App.User.' + APP.USER_ID)
    	.notification((notification) => {
    	//if permission is granted then notify user
        if (Notification.permission === 'granted') {

        	//specify any additional options like: icon,image
        	var options = {
    		    body: notification.body
    		  };

            //notification title, link is optional but body is mandatory
            if (_.isUndefined(notification.title)) {
                notification.title = '';
            }

    		//create notification
            var notification_obj = new Notification(notification.title, options);

            //if action defined & clicked take user to that link
            if (!_.isUndefined(notification.link)) {
                notification_obj.onclick = function() {
                   window.open(notification.link);
                };
            }
        }
    });
}