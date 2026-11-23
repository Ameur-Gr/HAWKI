<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Blablador IS UPDATING!</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <x-css-layers/>
    <x-early-frontend-bridge/>
</head>
<body>
<div class="container">
    <div class="content">
        <img id="blablador_logo" src="{{ asset('img/blablador.svg') }}" alt="Blablador">
        <h1>Welcome to Blablador</h1>
        <img src="https://i.pinimg.com/originals/ed/77/47/ed7747ca797333eb6447917b803af306.gif" alt="">
        <h2>We are updating Blablador right now!<br>Please try again later :)</h2>
    </div>
</div>

</body>
</html>

<style>
    @import url("https://fonts.googleapis.com/css2?family=Fira+Sans:wght@300;400;500;600;700&display=swap");

    body {
        overflow: hidden;
        -ms-overflow-style: none;
        font-family: "Fira Sans", sans-serif;
        color: var(--text-color);
        background-color: var(--background-color);
        background-color: black;
    }

    .container {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        color: white;
    }

    .content {
        margin: auto;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        height: 100%;
    }

    h2 {
        text-align: center;
    }

    #blablador_logo {
        max-width: 10rem;
        height: auto;
    }

</style>
