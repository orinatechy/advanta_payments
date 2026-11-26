<?php

test('login page responds successfully', function () {
    $this->get(route('login'))->assertOk();
});
