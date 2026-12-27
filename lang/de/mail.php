<?php

// Ohne Du und ohne Sie, wie die Seiten.
return [
    'hello' => 'Hallo :name,',
    'hello_nobody' => 'Guten Tag,',
    'to_order' => 'Bestellung ansehen',
    'questions' => 'Fragen zur Veranstaltung? Einfach auf diese E-Mail antworten.',

    'tickets' => [
        'subject' => 'Karten für :event',
        'body' => 'hier ist die Karte für :event. Am Einlass reicht der Code auf dem Handy oder auf Papier.|hier sind die :count Karten für :event. Am Einlass reicht je Person ein Code, auf dem Handy oder auf Papier.',
        'alt' => 'Code für den Einlass, :type',
        'no_images' => 'Kein Code zu sehen? Er steht auch auf der Seite der Bestellung.',
        'keep' => 'Jeder Code gilt einmal. Wer ihn hat, kommt damit hinein, also bitte nicht öffentlich teilen.',
    ],
    'moved' => [
        'subject' => 'Neuer Termin: :event',
        'body' => ':event ist verlegt. Der neue Termin ist :when. Bisher war es :previous. :valid Wer am neuen Termin nicht kann, antwortet bitte auf diese E-Mail.',
        'valid' => 'Die Karten gelten weiter.',
        'some_valid' => 'Karten, für die gerade eine Erstattung läuft, gelten nicht. Alle anderen gelten weiter.',
    ],
    'called_off' => [
        'subject' => 'Abgesagt: :event',
        'body' => ':event am :when findet nicht statt. :refund',
        'refund' => 'Um die Erstattung kümmert sich :seller. Sobald das Geld unterwegs ist, kommt noch eine E-Mail.',
    ],
    'refunded' => [
        'subject' => 'Erstattung für :event',
        'body' => 'eine Karte für :event ist storniert und wird erstattet. Das Geld kommt auf dem Weg zurück, auf dem es bezahlt wurde. Das dauert meistens ein paar Werktage.|:count Karten für :event sind storniert und werden erstattet. Das Geld kommt auf dem Weg zurück, auf dem es bezahlt wurde. Das dauert meistens ein paar Werktage.',
    ],
    'cancelled' => [
        'subject' => 'Storniert: :event',
        'body' => 'eine Karte für :event ist storniert und gilt nicht mehr.|:count Karten für :event sind storniert und gelten nicht mehr.',
    ],
    'chargeback' => [
        'subject' => 'Karten für :event gelten nicht mehr',
        'body' => 'die Bank hat die Zahlung für die Bestellung :number zurückgeholt. Die Karten für :event gelten deshalb nicht mehr. War das ein Versehen, hilft eine Antwort auf diese E-Mail.',
    ],
    'overbooked' => [
        'subject' => 'Leider keine Plätze mehr: :event',
        'body' => 'die Zahlung für :event kam erst an, als keine Plätze mehr frei waren. Es gibt deshalb leider keine Karten. :seller erstattet den Betrag von :total.',
    ],
    // Statt „overbooked“, wenn der Termin abgesagt ist.
    'paid_late' => [
        'subject' => 'Abgesagt: :event',
        'body' => 'die Zahlung für :event am :when ist angekommen, aber die Veranstaltung findet nicht statt. Es gibt deshalb keine Karten. :seller erstattet den Betrag von :total.',
    ],
    'paid_late_seller' => [
        'subject' => 'Bitte erstatten: Bestellung :number für :event',
        'body' => ':event am :when ist abgesagt, und trotzdem kam noch eine Zahlung an. Die Bestellung :number von :name hat keine Karten bekommen. Bitte :total erstatten.',
    ],
    'refund_failed_seller' => [
        'subject' => 'Erstattung fehlgeschlagen: Bestellung :number für :event',
        'body' => 'eine Erstattung für die Bestellung :number von :name ging nicht durch. Betroffen: :tickets. Dafür ist kein Geld geflossen. :good_again Bitte im Control Panel noch einmal erstatten, sobald für diese Bestellung keine andere Erstattung läuft: an der Bestellung, oder unter Zahlungen, wenn die Karte schon benutzt ist. Warum es nicht ging, sagt der Zahlungsanbieter.',
        'good_again' => 'Was noch nicht benutzt ist, gilt für :event am :when wieder.',
    ],
    'refund_came_back_seller' => [
        'subject' => 'Erstattung kam zurück: Bestellung :number für :event',
        'body' => 'eine Erstattung für die Bestellung :number von :name für :event am :when ist nicht angekommen, das Geld ist wieder da. :cancelled Bitte klären, wie :name das Geld bekommt, zum Beispiel per Überweisung oder mit einer neuen Erstattung unter Zahlungen. Läuft schon eine neue Erstattung, ist nichts zu tun.',
        'cancelled' => 'Betroffen: :tickets. Das bleibt storniert.',
    ],
    'overbooked_seller' => [
        'subject' => 'Bitte erstatten: Bestellung :number für :event',
        'body' => 'eine Zahlung kam an, als für :event am :when keine Plätze mehr frei waren. Die Bestellung :number von :name hat keine Karten bekommen. Bitte :total erstatten oder die Plätze erhöhen und eine neue Bestellung vereinbaren.',
    ],
];
