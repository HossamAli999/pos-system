// The clock, morning or evening, and the prayer times in the header
// (layouts/partials/day_clock.blade.php). Times are moments, shown in the
// business's own time zone whatever this device is set to.
$(document).ready(function() {
    var box = $('#day_clock');
    if (!box.length) {
        return;
    }
    var day = box.data('day');
    var format = new Intl.DateTimeFormat((day.locale === 'ar' ? 'ar-EG' : 'en-US') + '-u-nu-latn', {
        timeZone: day.time_zone, hour: '2-digit', minute: '2-digit', hourCycle: day.hour12 ? 'h12' : 'h23',
    });
    var hours = new Intl.DateTimeFormat('en-US', { timeZone: day.time_zone, hour: 'numeric', hourCycle: 'h23' });
    var clock = function(seconds) { return format.format(new Date(seconds * 1000)); };
    var player = null;
    var asked = 0;

    var saved = function(key, value) {
        try {
            if (value === undefined) {
                return localStorage.getItem(key);
            }
            localStorage.setItem(key, value);
        } catch (e) {}
        return null;
    };
    var prayers = function() {
        return $.map(day.days, function(d) { return $.grep(d.times, function(t) { return t.prayer; }); });
    };
    var play = function() {
        stop();
        player = new Audio(day.sound || day.tone);
        var started = player.play();
        // a browser may refuse sound before the first click on the page
        if (started) { started.catch(function() {}); }
    };
    var stop = function() {
        if (player) {
            player.pause();
            player = null;
        }
    };

    var announce = function(prayer) {
        // one alert per prayer, whatever number of tabs is open
        if (saved('pos-adhan-off') === '1' || Number(saved('pos-adhan-last')) >= prayer.at) {
            return;
        }
        saved('pos-adhan-last', prayer.at);
        toastr.info(clock(prayer.at), day.text.now.replace(':prayer', prayer.name), {
            timeOut: 60000, extendedTimeOut: 10000, closeButton: true, onHidden: stop, onclick: stop,
        });
        play();
    };

    var draw = function() {
        var now = Math.floor(Date.now() / 1000);
        var hour = Number(hours.format(new Date()));
        box.find('.day-clock__time').text(clock(now));
        box.find('.day-clock__now > i').attr('class', 'fas ' + (hour >= 4 && hour < 12 ? 'fa-sun' : hour >= 12 && hour < 17 ? 'fa-cloud-sun' : 'fa-moon'));
        if (!day.enabled) {
            return;
        }
        var next = null;
        $.each(prayers(), function(i, t) {
            if (t.at <= now && now < t.at + 120) {
                announce(t);
            }
            if (!next && t.at > now) {
                next = t;
            }
        });
        if (next) {
            var minutes = Math.ceil((next.at - now) / 60);
            var left = Math.floor(minutes / 60) + ':' + ('0' + minutes % 60).slice(-2);
            box.find('.day-clock__next > span').empty()
                .append($('<b>').text(next.name), ' ', $('<bdi>').text(clock(next.at)), ' ', $('<small>').text(day.text.in.replace(':time', left)));
        }
        var today = $.grep(day.days, function(d) { return d.times[d.times.length - 1].at > now; })[0] || day.days[0];
        box.find('.day-clock__list').html($.map(today.times, function(t) {
            return $('<li>').toggleClass('is-next', !!next && t.at === next.at).toggleClass('is-past', t.at <= now)
                .append($('<span>').text(t.name), $('<bdi>').text(clock(t.at)))[0];
        }));
        // a page left open overnight asks for the coming days
        var end = day.days[day.days.length - 1].times[0].at;
        if (now > end && now - asked > 600) {
            asked = now;
            $.getJSON(day.refresh, function(fresh) { $.extend(day, fresh); draw(); });
        }
    };

    $('#adhan_alert').prop('checked', saved('pos-adhan-off') !== '1').on('change', function() {
        saved('pos-adhan-off', this.checked ? '0' : '1');
        if (!this.checked) { stop(); }
    });
    $('#adhan_try').on('click', play);
    box.on('click', '.day-clock__menu', function(e) { e.stopPropagation(); });
    box.on('hidden.bs.dropdown', stop);

    draw();
    setInterval(draw, 10000);
});
