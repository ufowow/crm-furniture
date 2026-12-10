<?php

/*
|--------------------------------------------------------------------------
| Тексты уведомлений (спека §15.2, §15.7)
|--------------------------------------------------------------------------
|
| Шаблоны по коду события. Все подставляемые значения экранируются
| (htmlspecialchars) в MessageRenderer до вставки — parse_mode HTML.
| Названия понятий («заказ», «изделие») подставляются из терминологии
| мастерской ключом :term / :product_term.
*/

return [
    'order.created' => "<b>:term №:number</b> — создан\nКлиент: :client",

    'order.status_changed' => "<b>:term №:number</b>\nСтатус: :old_status → :new_status",

    'order.overdue' => "<b>:term №:number — просрочен</b>\nСрок был: :due_date\nКлиент: :client",

    'order.margin_low' => "<b>Низкая маржа: :term №:number</b>\nПлановая маржа: :margin_percent %",

    'stock.low' => "<b>Заканчивается на складе</b>\n:name — осталось :qty :unit (минимум :min)",

    'stock.shortage_for_order' => "<b>Под :term №:number не хватает :qty :unit</b>\n:name",

    'stock.writeoff_shortage' => "<b>Не хватило при списании — :term №:number</b>\n:name: не хватило :qty :unit",

    'task.assigned' => "<b>Новое задание</b>\n:title (:term №:number)",

    'price.margin_drop' => "<b>Маржа упала ниже порога</b>\nПодорожание «:name» на :percent %\nМаржа «:product_term»: :margin_percent %",

    'digest.daily' => "<b>Утро :date</b>\nСоздано за вчера: :created_yesterday\nОтгружено за вчера: :shipped_yesterday\nСо сроком сегодня: :due_today\nМатериалов ниже минимума: :low_materials",

    // The financial part of the digest — only for the recipients with
    // finance.view_profit / products.view_cost (spec §15.1.4).
    'digest.daily_financial' => "Выручка за вчера: :revenue_yesterday\nПрибыль за вчера: :profit_yesterday",

    // A link to the record instead of the inline buttons (§15.6 are postponed).
    'open' => 'Открыть: :url',
];
