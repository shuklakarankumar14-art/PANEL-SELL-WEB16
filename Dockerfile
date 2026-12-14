FROM php:8.3-apache
ENV PORT=10000
COPY index.php /var/www/html/
RUN printf '<Directory /var/www/html>\nFallbackResource /index.php\nCGIPassAuth On\n</Directory>\n' > /etc/apache2/conf-enabled/app.conf
CMD sed -i "s/^Listen .*/Listen $PORT/" /etc/apache2/ports.conf && sed -i "s/:80>/:$PORT>/" /etc/apache2/sites-available/000-default.conf && apache2-foreground
